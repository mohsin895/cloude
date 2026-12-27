import type { Metadata } from "next";
import Link from "next/link";
import { Icon } from "@nelsis/ui";
import { getKbCategories, searchKb } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section } from "@/components/site/Section";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";

export const metadata: Metadata = pageMetadata({
  title: "Knowledge Base: Step-by-Step Guides",
  description: "Step-by-step guides for NELSIS CLOUD: account security, invoices, domains and DNS, email setup and more.",
  path: "/knowledge-base",
});

export const dynamic = "force-dynamic";

export default async function KbPage({ searchParams }: { searchParams: Promise<{ q?: string; kind?: string }> }) {
  const sp = await searchParams;
  const q = (sp.q ?? "").trim().slice(0, 100);
  const kind = sp.kind === "troubleshooting" ? "troubleshooting" : undefined;
  const [cats, hits] = await Promise.all([getKbCategories(), q.length >= 2 ? searchKb(q, kind) : null]);
  return (
    <>
      <PageHero crumbs={[{ name: "Knowledge Base", path: "/knowledge-base" }]} eyebrow="Help center" title="Step-by-step guides for everything you set up" lead="Short, tested instructions for your account, domains, email and servers. Can't find it? Our support team is a ticket away." illustration="managed" />
      <Section>
        <form role="search" action="/knowledge-base" className="mb-8 flex max-w-2xl flex-wrap gap-2" aria-label="Search the knowledge base">
          <input type="search" name="q" defaultValue={q} minLength={2} maxLength={100} placeholder="Search guides, e.g. “DNS not updating”" aria-label="Search" className="type-body-md h-11 min-w-0 flex-1 rounded-md border border-line bg-surface px-3 text-ink" />
          <select name="kind" defaultValue={kind ?? ""} aria-label="Type" className="type-body-md h-11 rounded-md border border-line bg-surface px-3 text-ink"><option value="">All guides</option><option value="troubleshooting">Troubleshooting only</option></select>
          <button type="submit" className="type-label h-11 rounded-md bg-primary px-5 text-on-primary">Search</button>
        </form>
        {hits ? (
          <div className="mb-10" data-testid="kb-results">
            <h2 className="type-heading-md text-ink">{hits.ok ? `${hits.data.length} result${hits.data.length === 1 ? "" : "s"} for “${q}”` : "Search is unavailable"}</h2>
            {hits.ok && hits.data.length === 0 ? <p className="type-body-md mt-3 text-ink-muted">Nothing matched. Try fewer words, or <Link href="/contact?topic=support" className="text-primary underline">contact support</Link>.</p> : null}
            {hits.ok ? <ul className="mt-4 flex flex-col divide-y divide-line rounded-xl border border-line bg-surface">{hits.data.map((h) => (
              <li key={h.slug}><Link href={`/knowledge-base/${h.slug}`} className="block px-5 py-4 hover:bg-surface-sunken"><span className="type-label text-ink">{h.title}</span>{h.kind === "troubleshooting" ? <span className="type-body-sm ml-2 rounded-full bg-warning-soft px-2 py-0.5 text-ink">Troubleshooting</span> : null}<span className="type-body-sm block text-ink-muted">{h.category} · {h.summary}</span></Link></li>
            ))}</ul> : null}
          </div>
        ) : null}
        {!cats.ok ? <ApiUnavailable what="The knowledge base" /> : (
          <div className="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
            {cats.data.map((c) => (
              <section key={c.slug} aria-labelledby={`kb-${c.slug}`} className="flex flex-col rounded-xl border border-line bg-surface p-6">
                <span className="inline-flex size-10 items-center justify-center rounded-md bg-primary-soft text-primary-soft-ink"><Icon name="book" size="lg" /></span>
                <h2 id={`kb-${c.slug}`} className="type-heading-md mt-4 text-ink">{c.name}</h2>
                <p className="type-body-sm text-ink-muted">{c.description}</p>
                <ul className="mt-4 flex flex-col divide-y divide-line border-t border-line">
                  {c.articles.map((a) => (
                    <li key={a.slug}><Link href={`/knowledge-base/${a.slug}`} className="group flex items-center justify-between gap-3 py-3 type-body-md text-ink hover:text-primary"><span>{a.title}{a.kind === "troubleshooting" ? <span className="type-body-sm ml-2 rounded-full bg-warning-soft px-2 py-0.5 text-ink">Troubleshooting</span> : null}</span><Icon name="chevronRight" size="sm" className="text-ink-subtle group-hover:text-primary" /></Link></li>
                  ))}
                </ul>
              </section>
            ))}
          </div>
        )}
      </Section>
    </>
  );
}
