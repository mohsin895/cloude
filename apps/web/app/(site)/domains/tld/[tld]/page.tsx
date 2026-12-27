import type { Metadata } from "next";
import { notFound } from "next/navigation";
import Link from "next/link";
import { getTlds } from "@/lib/api/endpoints";
import { pageMetadata, absoluteUrl, SITE_NAME } from "@/lib/seo";
import type { Tld } from "@/lib/api/types";
import { PageHero } from "@/components/site/PageHero";
import { Section, SectionHeader } from "@/components/site/Section";
import { DomainSearch } from "@/components/site/DomainSearch";
import { CtaBand } from "@/components/site/CtaBand";
import { JsonLd } from "@/components/site/JsonLd";

/* Programmatic landing page for one domain extension. Every fact on the page comes from the catalogue API (price, renewal, transfer,
   privacy, manual processing); nothing is invented, so a page exists only for an extension that is really sold. A page with no price
   is not indexed. Prices are shown in each currency the catalogue publishes. */
export const revalidate = 300;
export const dynamicParams = true;

const slugOf = (tld: string) => tld.replace(/^\./, "").toLowerCase();
const fmt = (minor: number | null | undefined, currency: string) =>
  minor == null ? null : new Intl.NumberFormat("en", { style: "currency", currency, maximumFractionDigits: currency === "BDT" ? 0 : 2 }).format(minor / 100);

async function find(slug: string): Promise<Tld | null> {
  const r = await getTlds();
  if (!r.ok) return null;
  return r.data.find((t) => slugOf(t.tld) === slug.toLowerCase()) ?? null;
}

export async function generateStaticParams() {
  const r = await getTlds();
  return r.ok ? r.data.map((t) => ({ tld: slugOf(t.tld) })) : [];
}

export async function generateMetadata({ params }: { params: Promise<{ tld: string }> }): Promise<Metadata> {
  const { tld } = await params;
  const t = await find(tld);
  if (!t) return { title: "Domain extension not found", robots: { index: false, follow: false } };
  const usd = t.prices.find((p) => p.currency === "USD") ?? t.prices[0];
  const price = usd ? fmt(usd.register_minor, usd.currency) : null;
  return pageMetadata({
    title: `Register a ${t.tld} domain${price ? ` from ${price} a year` : ""}`,
    description: `Search and register ${t.tld} domains with ${SITE_NAME}.${price ? ` First year from ${price}, with the renewal price shown up front.` : ""} DNS management included${t.privacy_available ? " and WHOIS privacy where the registry allows it" : ""}.`,
    path: `/domains/tld/${slugOf(t.tld)}`,
    noindex: !t.prices.some((p) => p.register_minor != null),
  });
}

export default async function TldPage({ params }: { params: Promise<{ tld: string }> }) {
  const { tld } = await params;
  const t = await find(tld);
  if (!t) notFound();
  const path = `/domains/tld/${slugOf(t.tld)}`;
  const priced = t.prices.filter((p) => p.register_minor != null);
  const offers = priced.map((p) => ({
    "@type": "Offer", priceCurrency: p.currency, price: ((p.register_minor ?? 0) / 100).toFixed(2), availability: "https://schema.org/InStock", url: absoluteUrl(path),
  }));
  return (
    <>
      {offers.length ? (
        <JsonLd data={{ "@context": "https://schema.org", "@type": "Product", name: `${t.tld} domain registration`, brand: { "@type": "Organization", name: SITE_NAME }, url: absoluteUrl(path), offers }} />
      ) : null}
      <PageHero
        crumbs={[{ name: "Domain Registration", path: "/domains" }, { name: t.tld, path }]}
        eyebrow="Domains"
        title={<>Register a <span className="type-mono-md">{t.tld}</span> domain</>}
        lead={t.manual ? `${t.tld} registrations are processed with the registry by our team. We will guide you through the required documents after you order.` : `Check whether your ${t.tld} name is available and register it in minutes. The renewal price is shown with the first-year price.`}
        aside={<DomainSearch readQueryParam />}
      />
      <Section labelledBy="tld-prices">
        <SectionHeader id="tld-prices" eyebrow="Pricing" title={`${t.tld} prices`} lead="Per year, as published in our catalogue." />
        {priced.length ? (
          <div className="overflow-x-auto rounded-lg border border-line bg-surface">
            <table className="w-full min-w-[420px] border-collapse type-body-sm">
              <caption className="sr-only">{t.tld} registration, renewal and transfer prices</caption>
              <thead className="bg-surface-sunken"><tr>{["Currency", "Register", "Renew", "Transfer"].map((h, i) => <th key={h} scope="col" className={`px-4 py-3 type-overline text-ink-muted ${i === 0 ? "text-left" : "text-right"}`}>{h}</th>)}</tr></thead>
              <tbody>
                {priced.map((p) => (
                  <tr key={p.currency} className="border-t border-line">
                    <th scope="row" className="px-4 py-3 text-left">{p.currency}</th>
                    <td className="px-4 py-3 text-right">{fmt(p.register_minor, p.currency) ?? "—"}</td>
                    <td className="px-4 py-3 text-right">{fmt(p.renew_minor, p.currency) ?? "—"}</td>
                    <td className="px-4 py-3 text-right">{fmt(p.transfer_minor, p.currency) ?? "—"}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : <p className="type-body text-ink-muted">Pricing for {t.tld} is available on request. <Link href="/contact" className="underline">Contact us</Link>.</p>}
        <ul className="mt-6 list-disc pl-5 type-body text-ink-muted">
          <li>{t.privacy_available ? "WHOIS privacy is available for this extension." : "This registry does not allow WHOIS privacy for this extension."}</li>
          <li>{t.promo ? "A first-year offer is currently active." : "Prices are the same every year of registration, apart from the renewal rate shown."}</li>
        </ul>
      </Section>
      <CtaBand title={`Have a ${t.tld} domain elsewhere?`} lead="Transfer it to NELSIS CLOUD and manage it beside your hosting and email." primary={{ label: "Transfer a domain", href: "/domains/transfer" }} secondary={{ label: "All domain prices", href: "/domains" }} />
    </>
  );
}
