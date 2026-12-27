import type { Metadata } from "next";
import Link from "next/link";
import { getFaqs } from "@/lib/api/endpoints";
import { faqLd, pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section, SectionHeader } from "@/components/site/Section";
import { FaqList } from "@/components/site/FaqSection";
import { JsonLd } from "@/components/site/JsonLd";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import type { Faq } from "@/lib/api/types";

export const revalidate = 300;
export const metadata: Metadata = pageMetadata({
  title: "Frequently Asked Questions",
  description: "Answers about NELSIS CLOUD accounts, payments, hosting, servers, domains and email.",
  path: "/faq",
});

const GROUPS = [
  ["general", "Account and support"], ["home", "Getting started"], ["pricing", "Pricing and billing"], ["domains", "Domains"],
  ["domain-transfer", "Domain transfers"], ["shared-hosting", "Hosting"], ["vps-hosting", "Servers"], ["business-email", "Email"],
] as const;

export default async function FaqPage() {
  const results = await Promise.all(GROUPS.map(([s]) => getFaqs(s)));
  const seen = new Set<string>();
  const groups = GROUPS.map(([id, label], i) => {
    const r = results[i];
    const items = r && r.ok ? r.data.filter((f) => (seen.has(f.question) ? false : (seen.add(f.question), true))) : [];
    return { id, label, items };
  }).filter((g) => g.items.length);
  const all: Faq[] = groups.flatMap((g) => g.items);
  return (
    <>
      {all.length ? <JsonLd data={faqLd(all)} /> : null}
      <PageHero crumbs={[{ name: "FAQ", path: "/faq" }]} eyebrow="Help" title="Frequently asked questions" lead={<>Quick answers to common questions. For step-by-step guides, visit the <Link href="/knowledge-base" className="text-primary underline underline-offset-4">knowledge base</Link>.</>} illustration="managed" />
      {groups.length ? (
        <Section>
          <div className="grid gap-10 lg:grid-cols-[220px_1fr]">
            <nav aria-label="FAQ topics" className="hidden lg:block"><ul className="sticky top-24 flex flex-col gap-1">{groups.map((g) => <li key={g.id}><a href={`#${g.id}`} className="type-label block rounded-sm px-3 py-1.5 text-ink-muted hover:bg-surface-sunken hover:text-ink">{g.label}</a></li>)}</ul></nav>
            <div className="flex flex-col gap-12">
              {groups.map((g) => (
                <section key={g.id} id={g.id} aria-labelledby={`${g.id}-h`} className="scroll-mt-24">
                  <SectionHeader id={`${g.id}-h`} title={g.label} />
                  <FaqList faqs={g.items} />
                </section>
              ))}
            </div>
          </div>
        </Section>
      ) : <Section><ApiUnavailable what="Help content" /></Section>}
    </>
  );
}
