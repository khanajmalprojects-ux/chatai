import { NextResponse } from "next/server";
import type { NextRequest } from "next/server";

/**
 * Per-request CSP with a fresh nonce.
 *
 * Next.js App Router renders inline hydration scripts. A static
 * `script-src 'self'` header blocks them, so the app does not hydrate in
 * production. Next.js reads the nonce from the request CSP header and adds it
 * to its own scripts automatically (see Next docs: content-security-policy).
 *
 * Keep this in sync with csp_header() in includes/shell.php on the PHP app.
 */
export function proxy(request: NextRequest) {
  const nonce = Buffer.from(crypto.randomUUID()).toString("base64");
  const isDev = process.env.NODE_ENV === "development";

  const csp = [
    "default-src 'self'",
    `script-src 'self' 'nonce-${nonce}' 'strict-dynamic' https://5gvci.com https://checkout.razorpay.com${isDev ? " 'unsafe-eval'" : ""}`,
    "style-src 'self' 'unsafe-inline'",
    "font-src 'self' data:",
    "img-src 'self' data: blob: https:",
    `connect-src 'self' ${process.env.BACKEND_BASE ?? "https://api.chataiopensource.com"}`,
    "media-src 'self' blob: https:",
    "frame-src https://checkout.razorpay.com https://*.razorpay.com https://5gvci.com",
    "frame-ancestors 'none'",
    "object-src 'none'",
    "base-uri 'self'",
    "form-action 'self' https://checkout.razorpay.com",
    "upgrade-insecure-requests",
  ].join("; ");

  const requestHeaders = new Headers(request.headers);
  requestHeaders.set("x-nonce", nonce);
  // Carry the normalized route into server metadata generation. This keeps
  // canonical URLs route-specific without trusting a client-supplied header.
  requestHeaders.set("x-canonical-path", request.nextUrl.pathname);
  requestHeaders.set("Content-Security-Policy", csp);

  const response = NextResponse.next({
    request: { headers: requestHeaders },
  });
  response.headers.set("Content-Security-Policy", csp);
  return response;
}

export const config = {
  matcher: [
    {
      // Skip API routes and static assets: they do not render HTML.
      source: "/((?!api|_next/static|_next/image|favicon.ico).*)",
      missing: [
        { type: "header", key: "next-router-prefetch" },
        { type: "header", key: "purpose", value: "prefetch" },
      ],
    },
  ],
};
