import type { NextRequest } from "next/server";

export const dynamic = "force-dynamic";
export const runtime = "nodejs";

/**
 * Proxy /api/<path> to the PHP backend that powers the real product.
 *
 * Configure BACKEND_BASE in Vercel (Project Settings ? Environment Variables),
 * e.g. https://api.chataiopensource.com  (no trailing slash)
 *
 * The backend must have CORS open for this origin, OR this proxy keeps the
 * browser same-origin so CORS is not an issue.
 */
const BACKEND = (process.env.BACKEND_BASE ?? "https://api.chataiopensource.com").replace(
  /\/+$/,
  ""
);

const ALLOW = new Set([
  "activity.php",
  "agent.php",
  "agent_battle.php",
  "analytics.php",
  "auth.php",
  "battle.php",
  "chat.php",
  "config.php",
  "create-order.php",
  "feedback.php",
  "funding_stats.php",
  "health.php",
  "leaderboard.php",
  "models.php",
  "redeem.php",
  "reveal.php",
  "rewards.php",
  "sandbox.php",
  "threads.php",
  "upload.php",
  "verify-payment.php",
  "vote.php",
  "supporter_delete.php",
]);

type Params = { params: Promise<{ path: string[] }> };

function bad(status: number, message: string) {
  return new Response(JSON.stringify({ ok: false, error: message }), {
    status,
    headers: { "content-type": "application/json; charset=utf-8" },
  });
}

async function handler(req: NextRequest, ctx: Params): Promise<Response> {
  const { path } = await ctx.params;
  const segments = path ?? [];
  const target = segments.join("/");

  // Only allow explicit single-segment PHP endpoints. Reject traversal,
  // nested paths, and anything not on the allowlist.
  if (!target || segments.length !== 1 || target.includes("..") || !ALLOW.has(target)) {
    return bad(404, "Not found");
  }

  if (["POST", "PUT", "PATCH", "DELETE"].includes(req.method)) {
    const origin = req.headers.get("origin");
    if (origin) {
      const allowed = new Set([
        req.nextUrl.origin,
        process.env.PUBLIC_SITE_URL,
        process.env.CHATAIOPS_SITE_URL,
      ].filter((value): value is string => Boolean(value)).map((value) => {
        try {
          return new URL(value).origin;
        } catch {
          return value.replace(/\/+$/, "");
        }
      }));
      let originValue: string;
      try {
        originValue = new URL(origin).origin;
      } catch {
        return bad(403, "Cross-origin request blocked");
      }
      if (!allowed.has(originValue)) {
        return bad(403, "Cross-origin request blocked");
      }
    }
  }

  const url = new URL(req.url);
  const upstream = `${BACKEND}/api/${target}${url.search}`;

  const headers = new Headers();
  const contentType = req.headers.get("content-type");
  if (contentType) headers.set("content-type", contentType);
  const cookie = req.headers.get("cookie");
  if (cookie) headers.set("cookie", cookie);
  const accept = req.headers.get("accept");
  if (accept) headers.set("accept", accept);
  const proxySecret = process.env.BACKEND_PROXY_SECRET;
  if (proxySecret) {
    headers.set("x-chatai-proxy", proxySecret);
    // Forward the real client IP. Without this, every visitor shares the
    // Vercel server IP for PHP rate limits and the free-chat usage gate.
    const forwardedFor = req.headers.get("x-forwarded-for");
    const realIp = req.headers.get("x-real-ip");
    if (forwardedFor) headers.set("x-forwarded-for", forwardedFor);
    else if (realIp) headers.set("x-forwarded-for", realIp);
  }
  // Forward the visitor's own provider key (BYOK) from localStorage so
  // api/chat.php can use it instead of the operator's server key.
  const byokKey = req.headers.get("x-api-key");
  if (byokKey) headers.set("x-api-key", byokKey);

  const init: RequestInit = {
    method: req.method,
    headers,
    // Do not forward the browser's Host / Origin / credentials to the backend.
    redirect: "manual",
  };

  if (req.method !== "GET" && req.method !== "HEAD") {
    // Uploads need to match MEDIA_MAX_BYTES (8 MB by default); other mutations
    // remain capped to 1 MB to reduce proxy abuse.
    const MAX_BODY_BYTES = target === "upload.php" ? 8_519_680 : 1_000_000;
    const contentLength = req.headers.get("content-length");
    if (contentLength && Number(contentLength) > MAX_BODY_BYTES) {
      return bad(413, "Request body too large");
    }
    const body = await req.arrayBuffer();
    if (body.byteLength > MAX_BODY_BYTES) {
      return bad(413, "Request body too large");
    }
    // Preserve multipart/form-data bodies (and their boundary) as raw bytes.
    // For non-multipart requests this also forwards the original bytes unchanged.
    init.body = body.byteLength > 0 ? body : undefined;
  }

  // Give the PHP backend a 30s deadline. This must NOT fire on a healthy
  // SSE stream: we clear it as soon as the upstream response headers arrive
  // (i.e. the stream is established), so only stalled connection setup is cut.
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 30_000);
  init.signal = controller.signal;

  let res: Response;
  try {
    res = await fetch(upstream, init);
  } catch (err) {
    clearTimeout(timeout);
    console.error("[api proxy] upstream request failed", target, err);
    return bad(502, "Upstream request failed");
  }
  clearTimeout(timeout);

  // Pass through the upstream content-type and body (including SSE streams).
  // Forward auth cookies and SSE buffering hints; avoid forwarding hop-by-hop
  // or encoding headers that would conflict with the streamed body.
  const outHeaders = new Headers();
  const resContentType = res.headers.get("content-type");
  if (resContentType) outHeaders.set("content-type", resContentType);
  const cacheControl = res.headers.get("cache-control");
  if (cacheControl) outHeaders.set("cache-control", cacheControl);
  const xAccel = res.headers.get("x-accel-buffering");
  if (xAccel) outHeaders.set("x-accel-buffering", xAccel);
  // Forward Set-Cookie. getSetCookie() preserves multiple cookies when present.
  const getSetCookie = (res.headers as Headers & { getSetCookie?: () => string[] }).getSetCookie;
  if (typeof getSetCookie === "function") {
    for (const cookieValue of getSetCookie.call(res.headers)) {
      outHeaders.append("set-cookie", cookieValue);
    }
  } else {
    const setCookie = res.headers.get("set-cookie");
    if (setCookie) outHeaders.append("set-cookie", setCookie);
  }

  return new Response(res.body, {
    status: res.status,
    statusText: res.statusText,
    headers: outHeaders,
  });
}

export const GET = handler;
export const POST = handler;
export const PUT = handler;
export const PATCH = handler;
export const DELETE = handler;
export const OPTIONS = handler;
