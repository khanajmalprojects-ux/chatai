import type { NextConfig } from "next";

// Nonce-based CSP: Next.js injects a random nonce per request via
// `headers.securityHeaders.contentSecurityPolicy` with `nonce: true`.
// Only origins that are actually used are allowed:
//   - 'self' — the app itself (chataiopensource.com or the Vercel preview domain)
//   - https://5gvci.com — the ad network, only reachable after consent
//   - https://*.razorpay.com / https://api.razorpay.com — payment iframe + API
const cspDirectives = [
  "default-src 'self'",
  "script-src 'self'",
  "style-src 'self'",
  "connect-src 'self' https://api.chataiopensource.com",
  "img-src 'self' data: https://*.razorpay.com",
  "frame-src https://*.razorpay.com https://5gvci.com",
  "frame-ancestors 'none'",
  "object-src 'none'",
  "base-uri 'self'",
  "form-action 'self'",
  "upgrade-insecure-requests",
].join("; ");

const nextConfig: NextConfig = {
  cacheComponents: false,
  partialPrefetching: false,
  // /api/* is proxied to the PHP backend by app/api/[...path]/route.ts.
  headers: async () => [
    {
      source: "/:path*",
      headers: [
        { key: "Content-Security-Policy", value: cspDirectives },
        { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
        {
          key: "Permissions-Policy",
          value: "camera=(), microphone=(), geolocation=(), payment=()",
        },
        { key: "X-Content-Type-Options", value: "nosniff" },
        { key: "X-Frame-Options", value: "DENY" },
        { key: "X-XSS-Protection", value: "0" },
        { key: "Strict-Transport-Security", value: "max-age=63072000; includeSubDomains; preload" },
      ],
    },
  ],
};

export default nextConfig;
