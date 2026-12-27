import type { Metadata } from "next";
import Link from "next/link";
import { StatCard } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { staffCatalog } from "@/lib/admin/catalog";

export const metadata: Metadata = { title: "Catalog" };

type Overview = {
  groups: number; products: { active: number; draft: number; total: number }; plans: { active: number; total: number };
  missing_prices: { id: string; name: string; product: string; product_id: string }[]; open_quote_requests: number; active_promotions: number; pools_unverified: number;
};

export default async function CatalogOverviewPage() {
  const res = await staffCatalog<Overview>("overview");
  if (!res.ok) return <><PageHeader title="Catalog & pricing" /><p className="type-body-md text-ink-muted">{res.problem.detail}</p></>;
  const o = res.data;
  return (
    <>
      <PageHeader title="Catalog & pricing" description="Everything customers can buy and what it costs: categories, products, packages, options, add-ons, prices, promotions, tax and capacity. Changes apply to the website and the pricing engine immediately and are recorded in the activity log." />
      <div className="mb-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Link href="/admin/catalog/products"><StatCard label="Active products" value={o.products.active} hint={`${o.products.draft} draft · ${o.groups} categories`} /></Link>
        <Link href="/admin/catalog/products"><StatCard label="Active plans" value={o.plans.active} hint={`${o.plans.total} in total`} /></Link>
        <Link href="/admin/catalog/promotions"><StatCard label="Live promotions" value={o.active_promotions} /></Link>
        <Link href="/admin/catalog/quotes?status=open"><StatCard label="Open quote requests" value={o.open_quote_requests} deltaTone={o.open_quote_requests ? "bad" : "neutral"} hint={o.open_quote_requests ? "Waiting for a reply" : "All answered"} /></Link>
      </div>
      <Section title="Needs attention">
        <ul className="flex flex-col gap-3">
          {o.missing_prices.length ? (
            <li className="rounded-lg border border-line bg-surface p-4">
              <p className="type-label text-ink">{o.missing_prices.length} active plan{o.missing_prices.length === 1 ? " has" : "s have"} no current price</p>
              <p className="type-body-sm mb-2 text-ink-muted">Customers can see these plans but cannot be quoted. Add a price or retire the plan.</p>
              <ul className="type-body-sm flex flex-wrap gap-2">{o.missing_prices.map((p) => <li key={p.id}><Link className="text-primary hover:underline" href={`/admin/catalog/plans/${p.id}`}>{p.product} — {p.name}</Link></li>)}</ul>
            </li>
          ) : null}
          {o.pools_unverified ? (
            <li className="rounded-lg border border-line bg-surface p-4">
              <p className="type-label text-ink">{o.pools_unverified} capacity pool{o.pools_unverified === 1 ? "" : "s"} not confirmed in the last 30 days</p>
              <p className="type-body-sm text-ink-muted">Availability shown to customers depends on these figures. <Link className="text-primary hover:underline" href="/admin/catalog/capacity">Review capacity</Link></p>
            </li>
          ) : null}
          {!o.missing_prices.length && !o.pools_unverified ? <li className="type-body-md text-ink-muted">Nothing needs attention.</li> : null}
        </ul>
      </Section>
    </>
  );
}
