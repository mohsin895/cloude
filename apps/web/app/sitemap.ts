import type { MetadataRoute } from "next";
import { products } from "@/lib/content/products";
import { getCmsPage, getKbCategories, getPosts, getTlds } from "@/lib/api/endpoints";
import { absoluteUrl } from "@/lib/seo";

export const revalidate = 3600;

export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  const fixed: [string, number, MetadataRoute.Sitemap[number]["changeFrequency"]][] = [
    ["/", 1, "daily"], ["/pricing", 0.9, "daily"], ["/domains", 0.9, "daily"], ["/domains/transfer", 0.7, "weekly"], ["/compare", 0.8, "daily"],
    ["/enterprise", 0.7, "monthly"], ["/data-centers", 0.7, "monthly"], ["/about", 0.5, "monthly"], ["/contact", 0.5, "monthly"],
    ["/blog", 0.6, "weekly"], ["/knowledge-base", 0.6, "weekly"], ["/faq", 0.6, "weekly"],
  ];
  const legalSlugs = ["terms-of-service", "privacy-policy", "refund-policy", "acceptable-use-policy", "sla"];
  const [posts, kb, tlds, legal] = await Promise.all([getPosts(1), getKbCategories(), getTlds(), Promise.all(legalSlugs.map((s) => getCmsPage(s)))]);
  // A legal page that is still a draft is noindex; listing it in the sitemap would contradict that.
  const published = legalSlugs.filter((_, i) => legal[i].ok && legal[i].data.status === "published");
  return [
    // No lastModified for pages whose content has no recorded change date: a made-up date teaches crawlers to ignore the field.
    ...fixed.map(([path, priority, changeFrequency]) => ({ url: absoluteUrl(path), priority, changeFrequency })),
    ...published.map((slug) => ({ url: absoluteUrl(`/legal/${slug}`), priority: 0.3, changeFrequency: "yearly" as const })),
    ...products.map((p) => ({ url: absoluteUrl(`/${p.slug}`), priority: 0.8, changeFrequency: "daily" as const })),
    ...(tlds.ok ? tlds.data.filter((t) => t.prices.some((p) => p.register_minor != null)).map((t) => ({ url: absoluteUrl(`/domains/tld/${t.tld.replace(/^\./, "").toLowerCase()}`), priority: 0.6, changeFrequency: "weekly" as const })) : []),
    ...(posts.ok ? posts.data.items.map((p) => ({ url: absoluteUrl(`/blog/${p.slug}`), lastModified: new Date(p.published_at), priority: 0.5 })) : []),
    ...(kb.ok ? kb.data.flatMap((c) => c.articles.map((a) => ({ url: absoluteUrl(`/knowledge-base/${a.slug}`), priority: 0.4 }))) : []),
  ];
}
