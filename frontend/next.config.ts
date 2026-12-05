import type { NextConfig } from "next";

/**
 * Production: nginx serves this app and routes /api, /sanctum, /webhooks and /horizon to Laravel,
 * so browser and API share one origin and Sanctum cookie sessions work without CORS.
 * Local development: set BACKEND_URL (e.g. http://127.0.0.1:8000) and Next.js proxies the same paths.
 */
const backend = process.env.BACKEND_URL;

const nextConfig: NextConfig = {
  output: "standalone",
  poweredByHeader: false,
  reactStrictMode: true,
  cacheComponents: true,
  partialPrefetching: true,
  turbopack: {
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
  async rewrites() {
    if (!backend) return [];
    return ["/api/:path*", "/sanctum/:path*", "/webhooks/:path*", "/horizon/:path*", "/vendor/horizon/:path*"].map((source) => ({
      source,
      destination: `${backend}${source}`,
    }));
  },
  async headers() {
    return [
      {
        source: "/:path*",
        headers: [
          { key: "X-Frame-Options", value: "DENY" },
          { key: "X-Content-Type-Options", value: "nosniff" },
          { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
        ],
      },
    ];
  },
};

export default nextConfig;
