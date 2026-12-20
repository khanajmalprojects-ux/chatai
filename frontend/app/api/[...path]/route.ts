import { NextRequest } from "next/server";

const backend = process.env.BACKEND_URL ?? "http://localhost:8000";
const proxySecret = process.env.BACKEND_PROXY_SECRET ?? "";

// Only these paths are exposed. Everything else returns 404 so the proxy
// cannot be used to reach arbitrary endpoints on the PHP host.
const ALLOWED = new Set([
  "chat.php", "vote.php", "agent.php", "agent_battle.php", "sandbox.php",
  "leaderboard.php", "models.php", "config.php", "upload.php", "threads.php",
  "activity.php", "analytics.php", "auth.php", "create-order.php",
  "feedback.php", "funding_stats.php", "health.php", "redeem.php",
  "reveal.php", "rewards.php", "verify-payment.php",
]);

const ALLOWED_METHODS = new Set(["GET", "POST", "PUT", "PATCH", "DELETE"]);

// Cap the forwarded body at 1 MB (up to ~500 KB of base64 images plus JSON).
const MAX_BODY_BYTES = 1024 * 1024;

// Headers the proxy must not forward. The key change from the old version:
// Origin is NO LONGER dropped — the browser's same-origin request carries
// chataiopensource.com as its Origin, and the PHP backend's CSRF check
// should be able to see it. The Vercel edge already enforces that the
// request is same-origin for the frontend domain, so forwarding it is
// safe. Host/encoding/length are re-derived by fetch.
const SKIP = new Set([
  "host",
  "connection",
  "content-length",
  "transfer-encoding",
  "accept-encoding",
]);

type Ctx = { params: Promise<{ path?: string[] }> };

function reject(status: number, message: string): Response {
  return new Response(JSON.stringify({ ok: false, error: message, code: "PROXY_REJECTED" }), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

async function proxy(req: NextRequest, ctx: Ctx) {
  const { path } = await ctx.params;
  const segments = path ?? [];

  // Reject traversal attempts: any segment containing ".." or starting with
  // an encoded dot-sequence (..%2e, %2e., .%2e) is blocked.
  for (const seg of segments) {
    if (seg.includes("..") || /%2e/i.test(seg)) {
      return reject(400, "Invalid path.");
    }
  }

  const pathname = segments.join("/");

  // Enforce the allowlist: only files at the top level of /api/ are exposed.
  if (segments.length !== 1 || !ALLOWED.has(pathname)) {
    return reject(404, "Not found.");
  }

  const method = req.method.toUpperCase();
  if (!ALLOWED_METHODS.has(method)) {
    return reject(405, "Method not allowed.");
  }

  const url = `${backend}/api/${pathname}${req.nextUrl.search}`;

  const headers = new Headers();
  req.headers.forEach((value, key) => {
    const k = key.toLowerCase();
    if (!SKIP.has(k) && k !== "x-forwarded-for" && k !== "x-chatai-proxy") {
      headers.set(key, value);
    }
  });

  // Forward the real client IP so the backend's rate limiter keys on the
  // end user, not the Vercel edge IP. The Vercel edge sets x-forwarded-for
  // with the client IP; we re-send it explicitly so it survives.
  const clientIp = req.headers.get("x-forwarded-for")?.split(",")[0]?.trim() ?? "";
  if (clientIp !== "") {
    headers.set("x-forwarded-for", clientIp);
  }

  // Shared-secret marker: the PHP backend will only trust x-forwarded-for when
  // this header is present and matches BACKEND_PROXY_SECRET. A direct request
  // to the PHP host without this header is treated as coming from REMOTE_ADDR.
  if (proxySecret !== "") {
    headers.set("x-chatai-proxy", proxySecret);
  }

  // Read the body with a size cap. For GET/DELETE there is no body.
  let body: string | undefined;
  if (method === "POST" || method === "PUT" || method === "PATCH") {
    const raw = await req.text();
    if (raw.length > MAX_BODY_BYTES) {
      return reject(413, "Request body too large.");
    }
    body = raw;
  }

  // Enforce an upstream timeout: if the PHP host hangs, we time out instead
  // of stalling the response. 30 s covers the longest legitimate LLM call.
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 30_000);

  let upstream: Response;
  try {
    upstream = await fetch(url, {
      method,
      headers,
      body,
      cache: "no-store",
      signal: controller.signal,
    });
  } catch (err: unknown) {
    clearTimeout(timeout);
    const msg = err instanceof Error ? err.message : "Upstream error";
    if (msg === "The operation was aborted") {
      return reject(504, "Upstream timed out.");
    }
    return reject(502, "Backend unreachable.");
  }
  clearTimeout(timeout);

  const isSse = upstream.headers.get("content-type")?.includes("text/event-stream") === true;

  return new Response(upstream.body, {
    status: upstream.status,
    headers: isSse
      ? {
          "Content-Type": "text/event-stream; charset=utf-8",
          "Cache-Control": "no-cache",
          "X-Accel-Buffering": "no",
        }
      : {
          "Content-Type": upstream.headers.get("content-type") ?? "application/json",
          "Cache-Control": "no-store",
        },
  });
}

export const GET = proxy;
export const POST = proxy;
export const PUT = proxy;
export const PATCH = proxy;
export const DELETE = proxy;
