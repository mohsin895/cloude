import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { getKbArticle, getKbCategories } from "@/lib/api/endpoints";
import { breadcrumbLd, pageMetadata } from "@/lib/seo";
import { JsonLd } from "@/components/site/JsonLd";
import { Markdown } from "@/components/site/Markdown";
import { HelpfulVote } from "../HelpfulVote";

export const revalidate = 300;

export async function generateStaticParams() {
  const r = await getKbCategories();
  return r.ok ? r.data.flatMap((c) => c.articles.map((a) => ({ slug: a.slug }))) : [];
}

type Props = { params: Promise<{ slug: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const { slug } = await params;
  const r = await getKbArticle(slug);
  if (!r.ok) return { title: "Article not found", robots: { index: false } };
  return pageMetadata({ title: r.data.title, description: r.data.summary, path: `/knowledge-base/${slug}`, type: "article", modifiedTime: r.data.updated_at });
}

export default async function KbArticlePage({ params }: Props) {
  const { slug } = await params;
  const [r, cats] = await Promise.all([getKbArticle(slug), getKbCategories()]);
  if (!r.ok) { if (r.status === 404) notFound(); throw new Error("Knowledge base temporarily unavailable"); }
  const a = r.data;
  const siblings = cats.ok ? cats.data.find((c) => c.slug === a.category_slug)?.articles.filter((x) => x.slug !== a.slug) ?? [] : [];
  return (
    <>
      <JsonLd data={breadcrumbLd([{ name: "Home", path: "/" }, { name: "Knowledge Base", path: "/knowledge-base" }, { name: a.title, path: `/knowledge-base/${a.slug}` }])} />
      <div className="mx-auto grid max-w-[1100px] gap-10 px-4 pb-20 pt-10 lg:grid-cols-[1fr_260px]">
        <article>
          <nav aria-label="Breadcrumb"><ol className="flex flex-wrap gap-1.5 type-body-sm text-ink-muted"><li><Link href="/knowledge-base" className="hover:text-ink hover:underline underline-offset-4">Knowledge Base</Link> /</li><li>{a.category_name}</li></ol></nav>
          <h1 className="type-heading-xl mt-4 text-ink">{a.title}</h1>
          {a.kind === "troubleshooting" ? <p className="type-overline mt-2 text-warning">Troubleshooting guide</p> : null}
          <p className="type-body-lg mt-3 text-ink-muted">{a.summary}</p>
          <Markdown className="mt-8">{a.body_md}</Markdown>
          <HelpfulVote slug={a.slug} />
          <p className="type-body-sm mt-10 border-t border-line pt-5 text-ink-subtle">Last updated <time dateTime={a.updated_at}>{a.updated_at}</time>. Still stuck? <Link href="/contact?topic=support" className="text-primary underline underline-offset-4">Contact support</Link>.</p>
        </article>
        {siblings.length ? (
          <aside aria-label={`More in ${a.category_name}`} className="lg:pt-12">
            <p className="type-overline text-ink-subtle">More in {a.category_name}</p>
            <ul className="mt-3 flex flex-col gap-2">{siblings.map((s) => <li key={s.slug}><Link href={`/knowledge-base/${s.slug}`} className="type-body-md text-ink hover:text-primary">{s.title}</Link></li>)}</ul>
          </aside>
        ) : null}
      </div>
    </>
  );
}
