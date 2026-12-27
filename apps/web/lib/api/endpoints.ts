import "server-only";
import { cache } from "react";
import { apiGet } from "./client";
import type {
  Category, CategoryPlans, CmsPage, Faq, KbArticle, KbCategory, KbSearchHit, Location, Paginated, Post, PostSummary, SiteConfig, Testimonial, Tld,
} from "./types";

/* One function per public endpoint. `cache()` de-duplicates calls within a single render;
   fetch's ISR cache shares results across requests. Tags let Laravel purge precisely. */

export const getSiteConfig = cache(() => apiGet<SiteConfig>("/site", { tags: ["site"], revalidate: 3600 }));

// Prices come back in every enabled currency, so pages stay static and the visitor's
// currency choice is applied on the client.
export const getCategories = cache(() => apiGet<Category[]>("/categories", { tags: ["catalog"] }));

export const getCategoryPlans = cache((slug: string) =>
  apiGet<CategoryPlans>(`/categories/${encodeURIComponent(slug)}/plans`, { tags: ["catalog", `catalog:${slug}`] })
);

export const getTlds = cache(() => apiGet<Tld[]>("/tlds", { tags: ["catalog", "tlds"] }));

export const getLocations = cache(() => apiGet<Location[]>("/locations", { tags: ["locations"], revalidate: 3600 }));

export const getTestimonials = cache(() => apiGet<Testimonial[]>("/testimonials", { tags: ["cms", "testimonials"] }));

export const getFaqs = cache((scope: string) => apiGet<Faq[]>("/faqs", { tags: ["cms", "faqs"], query: { scope } }));

export const getPosts = cache((page = 1, category?: string) =>
  apiGet<Paginated<PostSummary>>("/posts", { tags: ["cms", "posts"], query: { page, category } })
);
export const getPost = cache((slug: string) => apiGet<Post>(`/posts/${encodeURIComponent(slug)}`, { tags: ["cms", `post:${slug}`] }));

export const getKbCategories = cache(() => apiGet<KbCategory[]>("/kb/categories", { tags: ["cms", "kb"] }));
export const getKbArticle = cache((slug: string) => apiGet<KbArticle>(`/kb/articles/${encodeURIComponent(slug)}`, { tags: ["cms", `kb:${slug}`] }));

export const getCmsPage = cache((slug: string) => apiGet<CmsPage>(`/pages/${encodeURIComponent(slug)}`, { tags: ["cms", `page:${slug}`], revalidate: 3600 }));

/** Full-text search over published guides. Never cached: the query is the visitor's. */
export const searchKb = (q: string, kind?: string) => apiGet<KbSearchHit[]>("/kb/search", { revalidate: 0, query: { q, kind } });

// The status page is read straight from the API every minute: it must never show a stale "all clear".
export const getStatus = () => apiGet<import("./types").StatusSummary>("/status", { revalidate: 30, tags: ["status"] });
export const getStatusHistory = () => apiGet<{ days: number; incidents: import("./types").StatusIncident[] }>("/status/history", { revalidate: 60, tags: ["status"] });
export const getStatusIncident = (id: string) => apiGet<import("./types").StatusIncident>(`/status/incidents/${encodeURIComponent(id)}`, { revalidate: 30, tags: ["status"] });

export type TrackingConfig = { enabled: boolean; gtm_id: string | null; ga4_id: string | null; google_ads_id: string | null; meta_pixel_id: string | null };
/** Public tag IDs. All null while tracking is switched off in settings (the default). Never contains secrets. */
export const getTracking = cache(() => apiGet<TrackingConfig>("/tracking", { tags: ["tracking"], revalidate: 120 }));
