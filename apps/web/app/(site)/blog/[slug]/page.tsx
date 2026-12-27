import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge } from "@nelsis/ui";
import { getPost, getPosts } from "@/lib/api/endpoints";
import { articleLd, breadcrumbLd, pageMetadata } from "@/lib/seo";
import { JsonLd } from "@/components/site/JsonLd";
import { Markdown } from "@/components/site/Markdown";
import { CtaBand } from "@/components/site/CtaBand";

export const revalidate = 300;

export async function generateStaticParams() {
  const r = await getPosts(1);
  return r.ok ? r.data.items.map((p) => ({ slug: p.slug })) : [];
}

type Props = { params: Promise<{ slug: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const { slug } = await params;
  const r = await getPost(slug);
  if (!r.ok) return { title: "Article not found", robots: { index: false } };
  return pageMetadata({ title: r.data.title, description: r.data.excerpt, path: `/blog/${slug}`, type: "article", publishedTime: r.data.published_at, modifiedTime: r.data.updated_at });
}

export default async function PostPage({ params }: Props) {
  const { slug } = await params;
  const r = await getPost(slug);
  if (!r.ok) { if (r.status === 404) notFound(); throw new Error("Blog temporarily unavailable"); }
  const p = r.data;
  const date = new Date(p.published_at + "T00:00:00Z").toLocaleDateString("en-GB", { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" });
  return (
    <>
      <JsonLd data={[articleLd(p), breadcrumbLd([{ name: "Home", path: "/" }, { name: "Blog", path: "/blog" }, { name: p.title, path: `/blog/${p.slug}` }])]} />
      <article className="mx-auto max-w-[760px] px-4 pb-8 pt-10 md:pt-14">
        <nav aria-label="Breadcrumb" className="type-body-sm text-ink-muted"><Link href="/blog" className="hover:text-ink hover:underline underline-offset-4">← All articles</Link></nav>
        <header className="mt-6 flex flex-col gap-4 border-b border-line pb-8">
          <Badge tone="primary" className="self-start">{p.category}</Badge>
          <h1 className="type-heading-xl md:type-display-lg text-ink text-balance">{p.title}</h1>
          <p className="type-body-lg text-ink-muted">{p.excerpt}</p>
          <p className="type-body-sm text-ink-subtle">{p.author} · <time dateTime={p.published_at}>{date}</time> · {p.reading_minutes} min read</p>
        </header>
        <Markdown className="mt-8">{p.body_md}</Markdown>
      </article>
      <CtaBand title="Put it into practice" lead="Compare plans side by side, or ask our engineers which setup fits." primary={{ label: "Compare plans", href: "/compare" }} secondary={{ label: "Contact sales", href: "/contact?topic=sales" }} />
    </>
  );
}
