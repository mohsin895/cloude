import type { Metadata } from "next";

/* SEO helpers. SITE_URL must be set per environment (NEXT_PUBLIC_SITE_URL); the production
   domain is not assumed here. Every page builds metadata through `pageMetadata` so canonical
   URLs, Open Graph and Twitter cards stay consistent. */

export const SITE_URL = (process.env.NEXT_PUBLIC_SITE_URL || "http://localhost:3000").replace(/\/+$/, "");
export const SITE_NAME = "NELSIS CLOUD";
export const ORG_NAME = "Nelsis Limited";
export const TAGLINE = "Beyond Hosting. Complete Cloud Infrastructure.";

export const absoluteUrl = (path = "/") => `${SITE_URL}${path.startsWith("/") ? path : `/${path}`}`;

/** Search results show about 155-160 characters. Cut at a word boundary so a long generated description never ends mid-word. */
export function clampDescription(text: string, max = 160): string {
  const t = text.replace(/\s+/g, " ").trim();
  if (t.length <= max) return t;
  const cut = t.slice(0, max - 1);
  return `${cut.slice(0, Math.max(cut.lastIndexOf(" "), 80)).replace(/[,;:\s]+$/, "")}…`;
}

const OG_IMAGE = { url: "/opengraph-image", width: 1200, height: 630, alt: `${SITE_NAME}: ${TAGLINE}` };

export function pageMetadata({ title, description, path, type = "website", noindex = false, publishedTime, modifiedTime }: {
  title: string;
  description: string;
  path: string;
  type?: "website" | "article";
  noindex?: boolean;
  publishedTime?: string;
  modifiedTime?: string;
}): Metadata {
  const url = absoluteUrl(path);
  description = clampDescription(description);
  return {
    title,
    description,
    alternates: { canonical: url },
    robots: noindex ? { index: false, follow: true } : { index: true, follow: true, "max-image-preview": "large" },
    openGraph: {
      type,
      url,
      siteName: SITE_NAME,
      title: `${title} · ${SITE_NAME}`,
      description,
      locale: "en_US",
      images: [{ ...OG_IMAGE, url: absoluteUrl(OG_IMAGE.url) }],
      ...(type === "article" ? { publishedTime, modifiedTime } : {}),
    },
    twitter: { card: "summary_large_image", title: `${title} · ${SITE_NAME}`, description, images: [absoluteUrl(OG_IMAGE.url)] },
  };
}

/* ---------- JSON-LD builders (schema.org) ---------- */
import type { BreadcrumbList, FAQPage, Organization, WebSite, Product, BlogPosting, WithContext, ItemList } from "schema-dts";
import type { Faq, Plan, Post } from "./api/types";

export const organizationLd = (sameAs: string[] = [], email?: string): WithContext<Organization> => ({
  "@context": "https://schema.org",
  "@type": "Organization",
  "@id": absoluteUrl("/#organization"),
  name: SITE_NAME,
  legalName: ORG_NAME,
  url: SITE_URL,
  slogan: TAGLINE,
  ...(sameAs.length ? { sameAs } : {}),
  ...(email ? { contactPoint: { "@type": "ContactPoint", contactType: "customer support", email, availableLanguage: ["English", "Bengali"] } } : {}),
});

export const websiteLd = (): WithContext<WebSite> => ({
  "@context": "https://schema.org",
  "@type": "WebSite",
  "@id": absoluteUrl("/#website"),
  url: SITE_URL,
  name: SITE_NAME,
  publisher: { "@id": absoluteUrl("/#organization") },
  potentialAction: {
    "@type": "SearchAction",
    target: { "@type": "EntryPoint", urlTemplate: `${absoluteUrl("/domains")}?q={search_term_string}` },
    "query-input": "required name=search_term_string",
  } as WebSite["potentialAction"],
});

export const breadcrumbLd = (items: { name: string; path: string }[]): WithContext<BreadcrumbList> => ({
  "@context": "https://schema.org",
  "@type": "BreadcrumbList",
  itemListElement: items.map((it, i) => ({ "@type": "ListItem", position: i + 1, name: it.name, item: absoluteUrl(it.path) })),
});

/** Strip markdown to plain text for structured data. */
export const plainText = (md: string) => md.replace(/\[([^\]]+)\]\([^)]+\)/g, "$1").replace(/[*_`>#]/g, "").replace(/\s+/g, " ").trim();

export const faqLd = (faqs: Faq[]): WithContext<FAQPage> => ({
  "@context": "https://schema.org",
  "@type": "FAQPage",
  mainEntity: faqs.map((f) => ({ "@type": "Question", name: f.question, acceptedAnswer: { "@type": "Answer", text: plainText(f.answer_md) } })),
});

/** Plans as Products with one Offer per currency (monthly price, or the shortest cycle offered). */
export const plansLd = (categoryName: string, plans: Plan[], path: string): WithContext<ItemList> => ({
  "@context": "https://schema.org",
  "@type": "ItemList",
  name: `${categoryName} plans`,
  itemListElement: plans
    .filter((p) => p.prices.length)
    .map((p, i) => {
      const product: Product = {
        "@type": "Product",
        name: `${categoryName}: ${p.name}`,
        description: p.specs.map((s) => `${s.label} ${s.value}${s.unit ? ` ${s.unit}` : ""}`).join(", "),
        brand: { "@type": "Brand", name: SITE_NAME },
        offers: ["BDT", "USD"].flatMap((cur) => {
          const pr = p.prices.filter((x) => x.currency === cur).sort((a, b) => cycleOrder(a.cycle) - cycleOrder(b.cycle))[0];
          return pr
            ? [{
                "@type": "Offer" as const,
                price: (pr.amount_minor / 100).toFixed(2),
                priceCurrency: cur,
                availability: p.availability === "sold_out" ? "https://schema.org/OutOfStock" : p.availability === "limited" ? "https://schema.org/LimitedAvailability" : "https://schema.org/InStock",
                url: absoluteUrl(path),
              }]
            : [];
        }),
      };
      return { "@type": "ListItem", position: i + 1, item: product };
    }),
});

const cycleOrder = (c: string) => ["hourly", "monthly", "quarterly", "semiannual", "annual", "biennial", "triennial"].indexOf(c);

export const articleLd = (post: Post): WithContext<BlogPosting> => ({
  "@context": "https://schema.org",
  "@type": "BlogPosting",
  headline: post.title,
  description: post.excerpt,
  datePublished: post.published_at,
  dateModified: post.updated_at,
  author: { "@type": "Organization", name: post.author },
  publisher: { "@id": absoluteUrl("/#organization") },
  mainEntityOfPage: absoluteUrl(`/blog/${post.slug}`),
});
