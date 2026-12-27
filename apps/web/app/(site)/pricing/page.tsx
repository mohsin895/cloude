import type { Metadata } from "next";
import { getCategories, getCategoryPlans, getFaqs } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { pathForCategory } from "@/lib/content/products";
import { PageHero } from "@/components/site/PageHero";
import { Section, SectionHeader } from "@/components/site/Section";
import { PlanGrid } from "@/components/site/PlanGrid";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { FaqSection } from "@/components/site/FaqSection";
import { CtaBand } from "@/components/site/CtaBand";
import { CurrencySwitch } from "@/components/site/CurrencyProvider";

export const revalidate = 300;
export const metadata: Metadata = pageMetadata({
  title: "Pricing: Hosting, Servers, Email and Add-ons",
  description: "All NELSIS CLOUD prices in one place, in BDT or USD: hosting, VPS, VDS, dedicated and GPU servers, business email, SSL, CDN and backups.",
  path: "/pricing",
});

export default async function PricingPage() {
  const [cats, faqs] = await Promise.all([getCategories(), getFaqs("pricing")]);
  const list = cats.ok ? cats.data.filter((c) => c.plan_count > 0) : [];
  const plans = await Promise.all(list.map((c) => getCategoryPlans(c.slug)));
  const quoteOnly = cats.ok ? cats.data.filter((c) => c.plan_count === 0) : [];

  return (
    <>
      <PageHero crumbs={[{ name: "Pricing", path: "/pricing" }]} eyebrow="Pricing" title="Every price, in one place" lead="Prices come straight from our billing system. Switch currency or billing cycle in each section; regular prices are shown next to any offer." illustration="business" actions={<CurrencySwitch />} />
      {!cats.ok ? (
        <Section><ApiUnavailable /></Section>
      ) : (
        <>
          <nav aria-label="Pricing sections" className="sticky top-16 z-[var(--z-sticky)] border-b border-line bg-canvas/90 backdrop-blur-md">
            <ul className="mx-auto flex max-w-[1200px] gap-1 overflow-x-auto px-4 py-2">
              {list.map((c) => <li key={c.slug}><a href={`#${c.slug}`} className="type-label inline-flex h-8 items-center whitespace-nowrap rounded-full px-3 text-ink-muted hover:bg-surface-sunken hover:text-ink">{c.name}</a></li>)}
            </ul>
          </nav>
          {list.map((c, i) => {
            const r = plans[i];
            const href = pathForCategory(c.slug);
            return (
              <Section key={c.slug} id={c.slug} tone={i % 2 ? "subtle" : "default"} labelledBy={`${c.slug}-t`} className="scroll-mt-28">
                <SectionHeader id={`${c.slug}-t`} title={c.name} lead={c.summary} action={href ? <a href={href} className="type-label text-primary hover:underline underline-offset-4">Learn more →</a> : undefined} />
                {r && r.ok ? <PlanGrid plans={r.data.plans} categoryName={c.name} /> : <ApiUnavailable />}
              </Section>
            );
          })}
          {quoteOnly.length ? (
            <Section tone="subtle" labelledBy="quote-t">
              <SectionHeader id="quote-t" title="Quoted services" lead="These are priced to your requirements. We send a written quote before anything is charged." />
              <ul className="grid gap-4 md:grid-cols-2">
                {quoteOnly.map((c) => (
                  <li key={c.slug} className="flex flex-col gap-2 rounded-lg border border-line bg-surface p-5">
                    <h3 className="type-heading-sm text-ink">{c.name}</h3>
                    <p className="type-body-sm text-ink-muted">{c.summary}</p>
                    <a href={pathForCategory(c.slug) ?? "/contact"} className="type-label mt-2 text-primary hover:underline underline-offset-4">Request a quote →</a>
                  </li>
                ))}
              </ul>
            </Section>
          ) : null}
        </>
      )}
      <FaqSection result={faqs} title="Pricing questions" />
      <CtaBand title="Need a custom price for a larger deployment?" lead="Volume, long-term and multi-service agreements are available." primary={{ label: "Talk to sales", href: "/contact?topic=sales" }} secondary={{ label: "Enterprise", href: "/enterprise" }} />
    </>
  );
}
