import type { MetadataRoute } from "next";
import { absoluteUrl, SITE_URL } from "@/lib/seo";

export default function robots(): MetadataRoute.Robots {
  // Non-production deployments (previews, staging) are never indexed.
  const production = process.env.NELSIS_ENV === "production";
  return production
    ? { rules: [{ userAgent: "*", allow: "/", disallow: ["/api/", "/design-system", "/admin", "/account", "/auth", "/login", "/register", "/forgot-password", "/reset-password", "/verify-email", "/invite", "/cart", "/checkout", "/search", "/payments/", "/order/", "/status/confirm/", "/status/unsubscribe/", "/support/survey/"] }], sitemap: absoluteUrl("/sitemap.xml"), host: SITE_URL }
    : { rules: [{ userAgent: "*", disallow: "/" }] };
}
