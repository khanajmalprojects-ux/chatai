import { NextRequest } from "next/server";

const backend = process.env.BACKEND_URL ?? "http://localhost:8000";

// Headers the proxy must not forward. Dropping Origin is the important one: the
// backend rejects cross-origin state-changing requests, but here the browser
// talks to THIS app same-origin and we call the backend server-side, so there is
// no true cross-origin request. Host/encoding/length are re-derived by fetch.
const SKIP = new Set([
  "host",
  "origin",
  "connection",
  "content-length",
  "transfer-encoding",
  "accept-encoding",
]);

type Ctx = { params: Promise<{ path?: string[] }> };

async function proxy(req: NextRequest, ctx: Ctx) {
  const { path } = await ctx.params;
  const pathname = (path ?? []).join("/");
  const url = `${backend}/api/${pathname}${req.nextUrl.search}`;

  const headers = new Headers();
  req.headers.forEach((value, key) => {
    if (!SKIP.has(key.toLowerCase())) headers.set(key, value);
  });

  const method = req.method.toUpperCase();
  const body =
    method === "POST" || method === "PUT" || method === "PATCH"
      ? await req.text()
      : undefined;

  const upstream = await fetch(url, {
    method,
    headers,
    body,
    cache: "no-store",
  });

  return new Response(upstream.body, {
    status: upstream.status,
    headers: {
      "Content-Type": upstream.headers.get("content-type") ?? "application/json",
    },
  });
}

export const GET = proxy;
export const POST = proxy;
export const PUT = proxy;
export const PATCH = proxy;
export const DELETE = proxy;
