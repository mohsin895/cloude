import path from "node:path";
import type { NextConfig } from "next";
import { securityHeaders } from "./lib/security-headers";

const dev = process.env.NODE_ENV !== "production";
const cdn = process.env.NEXT_PUBLIC_CDN_URL?.replace(/\/+$/, "") || undefined;
// Ad and analytics hosts are allowed by the policy only when the deployment opts in (NELSIS_CSP_ADS=1).
const ads = process.env.NELSIS_CSP_ADS === "1";

const config: NextConfig = {
  // Container builds (deploy/docker/web.Dockerfile) set NELSIS_STANDALONE=1 to emit a self-contained server.
  ...(process.env.NELSIS_STANDALONE === "1" ? { output: "standalone" as const, outputFileTracingRoot: path.join(__dirname, "../..") } : {}),
  transpilePackages: ["@nelsis/ui"],
  reactStrictMode: true,
  poweredByHeader: false,
  compress: true,
  // Static assets go through the CDN when one is configured; the origin serves them otherwise.
  ...(cdn ? { assetPrefix: cdn } : {}),
  images: { formats: ["image/avif", "image/webp"], minimumCacheTTL: 60 * 60 * 24 * 30, deviceSizes: [640, 768, 1024, 1280, 1536], imageSizes: [32, 64, 128, 256, 384], remotePatterns: cdn ? [{ protocol: "https", hostname: new URL(cdn).hostname }] : [] },
  // Ticket attachments pass through Server Actions; the API enforces the real per-file and per-message limits.
  experimental: { serverActions: { bodySizeLimit: "30mb" }, optimizePackageImports: ["motion", "gsap"] },
  async headers() {
    return [
      { source: "/:path*", headers: securityHeaders({ dev, ads, cdn }) },
      // Signed-in and staff areas, the BFF and the sign-in flow must never be stored by a shared cache.
      ...["/account/:path*", "/admin/:path*", "/api/:path*", "/login", "/register", "/auth/:path*"].map((source) => ({ source, headers: [{ key: "Cache-Control", value: "no-store, private" }] })),
    ];
  },
};
export default config;
