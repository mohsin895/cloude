import type { Metadata } from "next";
import Link from "next/link";
import { apiGet } from "@/lib/api/client";
import type { CompareResult } from "@/lib/api/catalog";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section } from "@/components/site/Section";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { CurrencyLinks, minor } from "@/components/site/CatalogBits";

export const metadata: Metadata = { ...pageMetadata({ title: "Compare plans side by side", description: "Every specification of the plans you picked, row by row, with current prices.", path: "/compare/plans" }), robots: { index: false } };

export default async function ComparePlansPage({ searchParams }: { searchParams: Promise<{ plans?: string; currency?: string }> }) {
  const sp = await searchParams;
  const currency = sp.currency === "USD" ? "USD" : "BDT";
  const ids = (sp.plans ?? "").split(",").filter(Boolean).slice(0, 4);
  const res = ids.length >= 2 ? await apiGet<CompareResult>("/catalog/compare", { query: { plans: ids.join(","), currency }, revalidate: 60, tags: ["catalog"] }) : null;

  return (
    <>
      <PageHero crumbs={[{ name: "Compare", path: "/compare" }, { name: "Side by side", path: "/compare/plans" }]} eyebrow="Compare" title="Plans side by side" lead="Every specification we publish for these plans, from the same data our billing system uses. The strongest value in each row is marked." actions={<CurrencyLinks base="/compare/plans" current={currency} query={{ plans: ids.join(",") }} />} />
      <Section>
        {!res ? (
          <p className="type-body-lg text-ink-muted">Choose two to four plans to compare. <Link href="/search" className="text-primary underline">Find plans</Link></p>
        ) : !res.ok ? <ApiUnavailable /> : res.data.plans.length < 2 ? (
          <p className="type-body-lg text-ink-muted">Some of these plans are no longer available. <Link href="/search" className="text-primary underline">Find plans</Link></p>
        ) : (
          <div className="overflow-x-auto rounded-xl border border-line bg-surface">
            <table className="type-body-md w-full min-w-[640px] border-collapse">
              <caption className="sr-only">Plan comparison</caption>
              <thead>
                <tr className="border-b border-line">
                  <th scope="col" className="type-overline w-48 p-4 text-left text-ink-muted">Specification</th>
                  {res.data.plans.map((p) => (
                    <th key={p.id} scope="col" className="p-4 text-left align-top">
                      <span className="type-body-sm block font-normal text-ink-muted">{p.product.name}</span>
                      <span className="type-heading-sm block text-ink">{p.name}</span>
                      <span className="type-label mt-2 block tabular-nums text-ink">{p.price ? `${minor(p.price.monthly_equivalent_minor, currency)} / month` : p.availability === "quote" ? "Priced on request" : `Not sold in ${currency}`}</span>
                      {p.price && p.price.cycle !== "monthly" ? <span className="type-body-sm block font-normal text-ink-muted">billed {minor(p.price.amount_minor, currency)} per {p.price.cycle}</span> : null}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-line">
                {res.data.rows.map((r) => (
                  <tr key={r.key}>
                    <th scope="row" className="type-body-sm p-4 text-left font-normal text-ink-muted">{r.label}</th>
                    {r.values.map((v, i) => (
                      <td key={i} className={`p-4 ${r.best === i ? "font-semibold text-ink" : "text-ink"}`}>
                        {v ?? <span className="text-ink-subtle">—</span>}{r.best === i ? <span className="type-body-sm ml-2 font-normal text-success">Most</span> : null}
                      </td>
                    ))}
                  </tr>
                ))}
                <tr>
                  <th scope="row" className="p-4" />
                  {res.data.plans.map((p) => <td key={p.id} className="p-4"><Link href={`/order/${p.product.slug}/${p.slug}?currency=${currency}`} className="type-label inline-flex h-9 items-center rounded-md bg-primary px-3 text-primary-ink">{p.availability === "quote" ? "Request quote" : "Configure"}</Link></td>)}
                </tr>
              </tbody>
            </table>
          </div>
        )}
      </Section>
    </>
  );
}
