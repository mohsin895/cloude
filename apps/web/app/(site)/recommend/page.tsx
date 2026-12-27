import type { Metadata } from "next";
import Link from "next/link";
import { apiPost } from "@/lib/api/client";
import type { Recommendation } from "@/lib/api/catalog";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section } from "@/components/site/Section";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { PlanResultCard, minor } from "@/components/site/CatalogBits";

export const metadata: Metadata = pageMetadata({ title: "Help me choose a plan", description: "Tell us what you need and we will show the plan that covers it at the lowest price, with the reasons.", path: "/recommend" });

/* Needs per product type; keys match the API's recommendation rules. */
const NEEDS: Record<string, { label: string; fields: [string, string, string?][] }> = {
  hosting: { label: "Website hosting", fields: [["websites", "Websites"], ["storage_gb", "Storage", "GB"], ["databases", "Databases"], ["email_accounts", "Email accounts"]] },
  server: { label: "VPS / VDS / dedicated", fields: [["vcpu", "vCPU"], ["ram_gb", "Memory", "GB"], ["storage_gb", "NVMe storage", "GB"], ["bandwidth_tb", "Monthly traffic", "TB"]] },
  gpu: { label: "GPU server", fields: [["gpu_count", "GPUs"], ["vram_gb", "VRAM per GPU", "GB"], ["vcpu", "vCPU"], ["ram_gb", "Memory", "GB"]] },
  email: { label: "Business email", fields: [["mailboxes", "Mailboxes"], ["storage_gb", "Storage per mailbox", "GB"], ["domains", "Domains"]] },
};

export default async function RecommendPage({ searchParams }: { searchParams: Promise<Record<string, string | undefined>> }) {
  const sp = await searchParams;
  const type = sp.type && NEEDS[sp.type] ? sp.type : "server";
  const currency = sp.currency === "USD" ? "USD" : "BDT";
  const needs = Object.fromEntries(NEEDS[type]!.fields.map(([k]) => [k, sp[k]]).filter(([, v]) => v && Number(v) > 0).map(([k, v]) => [k, Number(v)]));
  const asked = Object.keys(needs).length > 0 || Boolean(sp.budget);
  const res = asked ? await apiPost<Recommendation>("/catalog/recommend", { type, needs, currency, budget_monthly: sp.budget ? Math.round(Number(sp.budget) * 100) : undefined }) : null;
  const control = "type-body-md h-10 w-full rounded-md border border-line bg-surface px-3 text-ink";

  return (
    <>
      <PageHero crumbs={[{ name: "Help me choose", path: "/recommend" }]} eyebrow="Help me choose" title="Tell us what you need" lead="We match your requirements against each plan’s published specifications and show the lowest-priced plan that covers all of them, with the reasons." />
      <Section>
        <nav aria-label="Product type" className="mb-6 flex flex-wrap gap-2">
          {Object.entries(NEEDS).map(([k, v]) => <Link key={k} href={`/recommend?type=${k}&currency=${currency}`} aria-current={k === type ? "page" : undefined} className="type-label rounded-full border border-line px-4 py-2 text-ink-muted aria-[current=page]:border-primary aria-[current=page]:bg-primary-soft aria-[current=page]:text-primary-soft-ink">{v.label}</Link>)}
        </nav>
        <form method="get" action="/recommend" className="mb-10 grid gap-4 rounded-xl border border-line bg-surface p-5 sm:grid-cols-2 lg:grid-cols-6">
          <input type="hidden" name="type" value={type} />
          {NEEDS[type]!.fields.map(([k, label, unit]) => (
            <label key={k} className="flex flex-col gap-1"><span className="type-label text-ink">{label}{unit ? ` (${unit})` : ""}</span><input type="number" name={k} min={0} step="any" defaultValue={sp[k]} className={control} /></label>
          ))}
          <label className="flex flex-col gap-1"><span className="type-label text-ink">Budget per month</span><input type="number" name="budget" min={0} step="any" defaultValue={sp.budget} className={control} /></label>
          <label className="flex flex-col gap-1"><span className="type-label text-ink">Currency</span><select name="currency" defaultValue={currency} className={control}><option>BDT</option><option>USD</option></select></label>
          <div className="lg:col-span-6"><button type="submit" className="type-label h-10 rounded-md bg-primary px-5 text-primary-ink">Recommend a plan</button><span className="type-body-sm ml-3 text-ink-muted">Leave a field empty if it doesn’t matter.</span></div>
        </form>

        {!res ? null : !res.ok ? <ApiUnavailable /> : res.data.recommended ? (
          <div aria-live="polite">
            <h2 className="type-heading-lg mb-4 text-ink">Our recommendation</h2>
            <div className="grid items-start gap-4 lg:grid-cols-[1.2fr_1fr]">
              <PlanResultCard plan={res.data.recommended} currency={currency}>
                <ul className="type-body-sm mb-2 flex flex-col gap-1">{res.data.recommended.reasons.map((r) => <li key={r} className="flex gap-2 text-ink"><span aria-hidden="true" className="text-success">✓</span>{r}</li>)}</ul>
              </PlanResultCard>
              {res.data.alternatives.length ? (
                <div>
                  <h3 className="type-heading-sm mb-3 text-ink">Also covers your needs</h3>
                  <div className="flex flex-col gap-3">{res.data.alternatives.map((p) => <PlanResultCard key={p.id} plan={p} currency={currency} />)}</div>
                </div>
              ) : null}
            </div>
          </div>
        ) : (
          <div aria-live="polite">
            <div className="mb-6 rounded-xl border border-line bg-surface p-6">
              <h2 className="type-heading-md text-ink">No standard plan covers all of that</h2>
              <p className="type-body-md mt-2 text-ink-muted">{res.data.message} <Link href="/custom-servers" className="text-primary underline">Request a custom configuration</Link>.</p>
            </div>
            {res.data.alternatives.length ? (
              <>
                <h3 className="type-heading-sm mb-3 text-ink">Closest plans</h3>
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                  {res.data.alternatives.map((p) => (
                    <PlanResultCard key={p.id} plan={p} currency={currency}>
                      <ul className="type-body-sm mb-2 flex flex-col gap-1">{p.gaps.map((g) => <li key={g.need} className="text-ink-muted">{g.need === "budget" ? `Over budget: ${minor(g.has ?? 0, currency)} / month` : `${g.label}: ${g.has === null ? "not specified" : g.has} (you need ${g.wanted})`}</li>)}</ul>
                    </PlanResultCard>
                  ))}
                </div>
              </>
            ) : null}
          </div>
        )}
      </Section>
    </>
  );
}
