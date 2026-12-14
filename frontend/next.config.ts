import type { NextConfig } from "next";

const nextConfig: NextConfig = {
  // This app is live data (battles, votes, Elo) — no aggressive component cache.
  cacheComponents: false,
  partialPrefetching: false,
  // /api/* is proxied to the PHP backend by app/api/[...path]/route.ts. That
  // route handler drops the Origin header, so the backend's CSRF guard sees a
  // non-browser request and does not block it.
};

export default nextConfig;
