import type { Metadata } from "next";
import Link from "next/link";
import { apiGetWithMeta } from "@/lib/api/client";
import { getLocations } from "@/lib/api/endpoints";
import { ATTRIBUTE_SETS, type CatalogPlan, type Facet } from "@/lib/api/catalog";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section } from "@/components/site/Section";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { CurrencyLinks, PlanResultCard } from "@/components/site/CatalogBits";
import { CompareToggle, CompareTray } from "@/components/site/CompareTray";

export const metadata: Metadata = pageMetadata({ title: "Find a plan: search hosting, servers and email", description: "Search every NELSIS CLOUD plan by name or specification, filter by CPU, memory, storage, price and location, and compare up to four.", path: "/search" });

type SP = Record<string, string | undefined>;

export default async function SearchPage({ searchParams }: { searchParams: Promise<SP> }) {
  const sp = await searchParams;
  const currency = sp.currency === "USD" ? "USD" : "BDT";
  const type = sp.type && ATTRIBUTE_SETS[sp.type] ? sp.type : "";
  const filterKeys = Object.keys(sp).filter((k) => /^min_[a-z0-9_]+$/.test(k) && sp[k]);
  const query: Record<string, string | undefined> = {
    q: sp.q || undefined, type: type || undefined, currency, location: sp.location || undefined, sort: sp.sort || undefined,
    max_monthly: sp.max && Number(sp.max) > 0 ? String(Math.round(Number(sp.max) * 100)) : undefined,
  };
  for (const k of filterKeys) query[`filters[${k.slice(4)}][min]`] = sp[k];
  const [res, locations] = await Promise.all([apiGetWithMeta<CatalogPlan[], { facets: Facet[] }>("/catalog/search", { query, revalidate: 60, tags: ["catalog"] }), getLocations()]);
  const facets = res.ok ? res.meta.facets ?? [] : [];
  const keep = Object.fromEntries(Object.entries(sp).filter(([k, v]) => v && k !== "currency")) as Record<string, string>;
  const control = "type-body-md h-10 rounded-md border border-line bg-surface px-3 text-ink";

  return (
    <>
      <PageHero crumbs={[{ name: "Find a plan", path: "/search" }]} eyebrow="Find a plan" title="Search every plan" lead="Search by name or what you need, narrow by specification, price and location, then compare up to four plans side by side." actions={<CurrencyLinks base="/search" current={currency} query={keep} />} />
      <Section>
        <form method="get" action="/search" role="search" className="mb-8 grid gap-3 rounded-xl border border-line bg-surface p-4 md:grid-cols-6">
          <input type="hidden" name="currency" value={currency} />
          <label className="flex flex-col gap-1 md:col-span-2"><span className="type-label text-ink">Search</span><input type="search" name="q" defaultValue={sp.q} placeholder="e.g. wordpress, linux, gpu" className={control} /></label>
          <label className="flex flex-col gap-1"><span className="type-label text-ink">Type</span>
            <select name="type" defaultValue={type} className={control}><option value="">All products</option>{Object.entries(ATTRIBUTE_SETS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></label>
          <label className="flex flex-col gap-1"><span className="type-label text-ink">Location</span>
            <select name="location" defaultValue={sp.location ?? ""} className={control}><option value="">Any</option>{(locations.ok ? locations.data : []).filter((l) => l.status === "live").map((l) => <option key={l.code} value={l.code}>{l.city}</option>)}</select></label>
          <label className="flex flex-col gap-1"><span className="type-label text-ink">Max per month ({currency})</span><input type="number" name="max" min={0} step="any" defaultValue={sp.max} className={control} /></label>
          <label className="flex flex-col gap-1"><span className="type-label text-ink">Sort</span>
            <select name="sort" defaultValue={sp.sort ?? "relevance"} className={control}><option value="relevance">Best match</option><option value="price">Price: low to high</option><option value="price_desc">Price: high to low</option></select></label>
          {facets.length ? (
            <fieldset className="grid gap-3 border-t border-line pt-3 sm:grid-cols-3 md:col-span-6 md:grid-cols-5">
              <legend className="type-label sr-only">Minimum specification</legend>
              {facets.map((f) => (
                <label key={f.key} className="flex flex-col gap-1"><span className="type-body-sm text-ink-muted">Min. {f.label}{f.unit ? ` (${f.unit})` : ""}</span>
                  <input type="number" name={`min_${f.key}`} min={0} max={f.max} step="any" defaultValue={sp[`min_${f.key}`]} placeholder={`${f.min}–${f.max}`} className={control} /></label>
              ))}
            </fieldset>
          ) : type ? null : <p className="type-body-sm text-ink-muted md:col-span-6">Choose a type to filter by CPU, memory, storage and more.</p>}
          <div className="flex gap-2 md:col-span-6"><button type="submit" className="type-label h-10 rounded-md bg-primary px-5 text-primary-ink">Search</button><Link href="/search" className="type-label inline-flex h-10 items-center px-3 text-ink-muted hover:text-ink">Reset</Link></div>
        </form>

        {!res.ok ? <ApiUnavailable /> : (
          <CompareTray currency={currency}>
            <p className="type-body-sm mb-4 text-ink-muted" aria-live="polite">{res.data.length} plan{res.data.length === 1 ? "" : "s"} found</p>
            {res.data.length ? (
              <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                {res.data.map((p) => <PlanResultCard key={p.id} plan={p} currency={currency} compareSlot={<CompareToggle id={p.id} name={`${p.product.name} ${p.name}`} />} />)}
              </div>
            ) : (
              <div className="rounded-xl border border-line bg-surface p-8 text-center">
                <p className="type-heading-sm text-ink">No plan matches all of that</p>
                <p className="type-body-md mt-2 text-ink-muted">Loosen a filter, try <Link href="/recommend" className="text-primary underline">Help me choose</Link>, or <Link href="/enterprise" className="text-primary underline">ask for a custom configuration</Link>.</p>
              </div>
            )}
          </CompareTray>
        )}
      </Section>
    </>
  );
}

