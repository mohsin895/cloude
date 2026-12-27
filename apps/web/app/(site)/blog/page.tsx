import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { getPosts } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section } from "@/components/site/Section";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";

export const revalidate = 300;
export const metadata: Metadata = pageMetadata({
  title: "Blog: Hosting, Servers and Infrastructure Guides",
  description: "Practical articles from the NELSIS CLOUD team on hosting, servers, email deliverability, security and choosing infrastructure.",
  path: "/blog",
});

const fmtDate = (d: string) => new Date(d + "T00:00:00Z").toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric", timeZone: "UTC" });

export default async function BlogPage() {
  const posts = await getPosts(1);
  const [first, ...rest] = posts.ok ? posts.data.items : [];
  return (
    <>
      <PageHero crumbs={[{ name: "Blog", path: "/blog" }]} eyebrow="Blog" title="Guides from the people who run the servers" lead="Practical, vendor-neutral advice on hosting, servers, email and security." illustration="business" />
      <Section>
        {!posts.ok ? <ApiUnavailable what="The blog" /> : !first ? <p className="type-body-lg text-ink-muted">No articles have been published yet.</p> : (
          <div className="flex flex-col gap-8">
            <Link href={`/blog/${first.slug}`} className="group grid gap-6 rounded-2xl border border-line bg-surface p-6 elevation-sm transition-colors hover:border-primary md:grid-cols-[1fr_1.2fr] md:p-8">
              <div className="flex flex-col justify-center gap-3">
                <Badge tone="primary" className="self-start">{first.category}</Badge>
                <h2 className="type-heading-xl text-ink group-hover:text-primary">{first.title}</h2>
                <p className="type-body-lg text-ink-muted">{first.excerpt}</p>
                <p className="type-body-sm text-ink-subtle"><time dateTime={first.published_at}>{fmtDate(first.published_at)}</time> · {first.reading_minutes} min read · {first.author}</p>
              </div>
              <div className="nc-gridlines min-h-48 rounded-xl border border-line bg-canvas-subtle" aria-hidden="true" />
            </Link>
            <ul className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
              {rest.map((p) => (
                <li key={p.slug}>
                  <article className="group relative flex h-full flex-col gap-3 rounded-lg border border-line bg-surface p-5 transition-colors hover:border-primary">
                    <Badge tone="neutral" className="self-start">{p.category}</Badge>
                    <h2 className="type-heading-md text-ink"><Link href={`/blog/${p.slug}`} className="after:absolute after:inset-0">{p.title}</Link></h2>
                    <p className="type-body-sm flex-1 text-ink-muted">{p.excerpt}</p>
                    <p className="type-body-sm text-ink-subtle"><time dateTime={p.published_at}>{fmtDate(p.published_at)}</time> · {p.reading_minutes} min read</p>
                  </article>
                </li>
              ))}
            </ul>
          </div>
        )}
      </Section>
    </>
  );
}
