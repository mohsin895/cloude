import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Icon, buttonVariants } from "@nelsis/ui";
import { getCategoryPlans, getFaqs, getLocations } from "@/lib/api/endpoints";
import { productBySlug, products, relatedLink } from "@/lib/content/products";
import { pageMetadata, plansLd } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section, SectionHeader } from "@/components/site/Section";
import { PlanGrid } from "@/components/site/PlanGrid";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { FeatureGrid } from "@/components/site/FeatureGrid";
import { FaqSection } from "@/components/site/FaqSection";
import { CtaBand } from "@/components/site/CtaBand";
import { JsonLd } from "@/components/site/JsonLd";
import { QuoteForm } from "@/components/site/QuoteForm";
import { ContactForm } from "@/components/site/ContactForm";

export const revalidate = 300;
export const dynamicParams = false;

export function generateStaticParams() {
  return products.map((p) => ({ slug: p.slug }));
}

type Props = { params: Promise<{ slug: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const { slug } = await params;
  const p = productBySlug[slug];
  if (!p) return {};
  return pageMetadata({ title: p.metaTitle, description: p.metaDescription, path: `/${p.slug}` });
}

export default async function ProductPage({ params }: Props) {
  const { slug } = await params;
  const p = productBySlug[slug];
  if (!p) notFound();

  const [plans, faqs, locations] = await Promise.all([getCategoryPlans(p.apiCategory), getFaqs(p.slug), getLocations()]);
  const locs = locations.ok ? locations.data.filter((l) => l.products.includes(p.apiCategory)) : [];
  const related = p.related.map(relatedLink).filter((x): x is NonNullable<typeof x> => Boolean(x));
  const quote = p.sales === "quote";

  return (
    <>
      {plans.ok && plans.data.plans.length ? <JsonLd data={plansLd(plans.data.category.name, plans.data.plans, `/${p.slug}`)} /> : null}
      <PageHero
        crumbs={[{ name: p.navLabel, path: `/${p.slug}` }]}
        eyebrow={p.eyebrow}
        title={p.title}
        lead={p.lead}
        highlights={p.highlights}
        illustration={p.illustration}
        actions={
          <>
            <a href="#plans" className={buttonVariants({ size: "lg" })}>{quote ? (p.slug === "custom-servers" ? "Configure a server" : "Start a conversation") : "See plans"}</a>
            <Link href={`/contact?topic=${quote ? "enterprise" : "sales"}`} className={buttonVariants({ size: "lg", variant: "secondary" })}>Talk to sales</Link>
          </>
        }
      />

      <Section id="plans" labelledBy="plans-title" className="scroll-mt-20">
        {quote ? (
          <div className="grid gap-10 lg:grid-cols-[1fr_1.5fr]">
            <SectionHeader id="plans-title" eyebrow={p.slug === "custom-servers" ? "Request a quote" : "Get in touch"} title={p.slug === "custom-servers" ? "Describe the server you need" : "Tell us about your infrastructure"} lead={p.details.items.join(" · ")} />
            <div className="rounded-2xl border border-line bg-surface p-6 elevation-sm md:p-8">
              {p.slug === "custom-servers" ? <QuoteForm locations={locations.ok ? locations.data : []} /> : <ContactForm defaultTopic="enterprise" submitLabel="Request a consultation" messageLabel="Your current setup and what you want us to manage" />}
            </div>
          </div>
        ) : (
          <>
            <SectionHeader id="plans-title" eyebrow="Plans" title={`${plans.ok ? plans.data.category.name : p.navLabel} plans`} lead="Every plan can be upgraded later. Choose a longer billing cycle to lower the monthly price." />
            {!plans.ok ? <ApiUnavailable /> : plans.data.plans.length ? <PlanGrid plans={plans.data.plans} categoryName={plans.data.category.name} /> : <ApiUnavailable what="This catalog" />}
          </>
        )}
      </Section>

      <Section tone="subtle" labelledBy="features-title">
        <SectionHeader id="features-title" eyebrow="Features" title={`What you get with ${p.navLabel}`} />
        <FeatureGrid items={p.features} />
      </Section>

      <Section labelledBy="use-title">
        <div className="grid gap-10 lg:grid-cols-2">
          <div>
            <SectionHeader id="use-title" eyebrow="Built for" title="Who it's for" />
            <ul className="flex flex-col gap-4">
              {p.useCases.map((u, i) => (
                <li key={u.title} className="flex gap-4">
                  <span className="type-mono-md inline-flex size-9 shrink-0 items-center justify-center rounded-full border border-line bg-surface text-primary">{String(i + 1).padStart(2, "0")}</span>
                  <div><h3 className="type-heading-sm text-ink">{u.title}</h3><p className="type-body-md text-ink-muted">{u.body}</p></div>
                </li>
              ))}
            </ul>
          </div>
          <div className="rounded-2xl border border-line bg-surface p-6 md:p-8">
            <h3 className="type-heading-lg text-ink">{p.details.title}</h3>
            <ul className="mt-5 flex flex-col gap-3">
              {p.details.items.map((d) => <li key={d} className="flex gap-3 type-body-md text-ink"><Icon name="check" className="mt-1 text-success" />{d}</li>)}
            </ul>
            {locs.length ? (
              <div className="mt-6 border-t border-line pt-5">
                <p className="type-overline text-ink-subtle">Available in</p>
                <ul className="mt-3 flex flex-wrap gap-2">
                  {locs.map((l) => <li key={l.code} className="type-label inline-flex items-center gap-1.5 rounded-full border border-line px-3 py-1 text-ink"><span className={`size-1.5 rounded-full ${l.status === "live" ? "bg-success" : "bg-warning"}`} aria-hidden="true" />{l.city}{l.status !== "live" ? " (soon)" : ""}</li>)}
                </ul>
                <Link href="/data-centers" className="type-label mt-3 inline-block text-primary hover:underline underline-offset-4">All data center locations →</Link>
              </div>
            ) : null}
          </div>
        </div>
      </Section>

      <FaqSection result={faqs} tone="subtle" title={`${p.navLabel} questions`} />

      {related.length ? (
        <Section labelledBy="rel-title">
          <SectionHeader id="rel-title" eyebrow="Pairs well with" title="Related services" />
          <ul className="grid gap-3 md:grid-cols-3">
            {related.map((r) => (
              <li key={r.href}>
                <Link href={r.href} className="group flex items-center gap-4 rounded-lg border border-line bg-surface p-4 transition-colors hover:border-primary">
                  <span className="inline-flex size-10 items-center justify-center rounded-md bg-primary-soft text-primary-soft-ink"><Icon name={r.icon} size="lg" /></span>
                  <span className="flex flex-1 flex-col"><span className="type-heading-sm text-ink">{r.label}</span><span className="type-body-sm text-ink-muted">{r.blurb}</span></span>
                  <Icon name="arrowRight" className="text-ink-subtle group-hover:text-primary" />
                </Link>
              </li>
            ))}
          </ul>
        </Section>
      ) : null}

      <CtaBand title={quote ? "Let's design it together" : `Ready to start with ${p.navLabel}?`} lead="Questions before you order? Our engineers will help you choose." primary={quote ? { label: "Contact sales", href: "/contact?topic=enterprise" } : { label: "Choose a plan", href: "#plans" }} secondary={{ label: "Compare plans", href: "/compare" }} />
    </>
  );
}
