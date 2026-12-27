import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Alert, Badge } from "@nelsis/ui";
import { getCmsPage } from "@/lib/api/endpoints";
import { breadcrumbLd, pageMetadata } from "@/lib/seo";
import { legalLinks } from "@/lib/content/nav";
import { JsonLd } from "@/components/site/JsonLd";
import { Markdown } from "@/components/site/Markdown";

/* Legal pages are managed in the CMS so lawyers can update them without a deploy.
   Drafts are clearly marked and kept out of search engines until published. */

export const revalidate = 3600;
export const dynamicParams = false;

const PAGES: Record<string, { title: string; description: string }> = {
  "terms-of-service": { title: "Terms of Service", description: "The terms that govern your use of NELSIS CLOUD services." },
  "privacy-policy": { title: "Privacy Policy", description: "How NELSIS CLOUD collects, uses and protects personal data." },
  "refund-policy": { title: "Refund Policy", description: "When and how NELSIS CLOUD issues refunds." },
  "acceptable-use-policy": { title: "Acceptable Use Policy", description: "What you may and may not do with NELSIS CLOUD services." },
  sla: { title: "Service Level Agreement", description: "Availability commitments, exclusions and service credits for NELSIS CLOUD." },
};

export function generateStaticParams() {
  return Object.keys(PAGES).map((slug) => ({ slug }));
}

type Props = { params: Promise<{ slug: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const { slug } = await params;
  const meta = PAGES[slug];
  if (!meta) return {};
  const r = await getCmsPage(slug);
  return pageMetadata({ title: meta.title, description: meta.description, path: `/legal/${slug}`, noindex: !r.ok || r.data.status !== "published" });
}

export default async function LegalPage({ params }: Props) {
  const { slug } = await params;
  const meta = PAGES[slug];
  if (!meta) notFound();
  const r = await getCmsPage(slug);
  return (
    <>
      <JsonLd data={breadcrumbLd([{ name: "Home", path: "/" }, { name: meta.title, path: `/legal/${slug}` }])} />
      <div className="mx-auto grid max-w-[1100px] gap-10 px-4 pb-20 pt-10 lg:grid-cols-[220px_1fr]">
        <nav aria-label="Legal documents" className="lg:pt-2">
          <p className="type-overline mb-3 text-ink-subtle">Legal</p>
          <ul className="flex flex-wrap gap-2 lg:flex-col lg:gap-1">
            {legalLinks.map((l) => (
              <li key={l.href}><Link href={l.href} aria-current={l.href === `/legal/${slug}` ? "page" : undefined} className={`type-label block rounded-sm px-3 py-1.5 ${l.href === `/legal/${slug}` ? "bg-primary-soft text-primary-soft-ink" : "text-ink-muted hover:bg-surface-sunken hover:text-ink"}`}>{l.label}</Link></li>
            ))}
          </ul>
        </nav>
        <article>
          <h1 className="type-heading-xl md:type-display-lg text-ink">{meta.title}</h1>
          {r.ok ? (
            <>
              <p className="type-body-sm mt-3 flex flex-wrap items-center gap-2 text-ink-muted">
                {r.data.status === "draft" ? <Badge tone="warning">Draft</Badge> : <Badge tone="success">In force</Badge>}
                Version {r.data.version}{r.data.effective_date ? <> · Effective <time dateTime={r.data.effective_date}>{r.data.effective_date}</time></> : null} · Updated <time dateTime={r.data.updated_at}>{r.data.updated_at}</time>
              </p>
              <Markdown className="mt-8">{r.data.body_md}</Markdown>
            </>
          ) : (
            <Alert tone="warning" title="This document is temporarily unavailable" className="mt-8">Please try again shortly or contact us for a copy.</Alert>
          )}
        </article>
      </div>
    </>
  );
}
