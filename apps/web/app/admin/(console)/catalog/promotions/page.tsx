import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { staffCatalog } from "@/lib/admin/catalog";
import { formatDateTime } from "@/lib/auth/format";
import { getStaff } from "@/lib/auth/session";
import { CURRENCIES } from "../fields";

export const metadata: Metadata = { title: "Promotions" };

type Promo = Record<string, unknown> & { id: string; kind: string; code: string | null; name: string | null; type: string; value: string; currency: string | null; active: boolean; stackable: boolean; starts_at: string | null; ends_at: string | null; redemptions_count: number; max_redemptions: number | null; first_cycle_only: boolean; recurring_cycles: number | null };

export default async function PromotionsPage({ searchParams }: { searchParams: Promise<{ state?: string }> }) {
  const { state } = await searchParams;
  const me = await getStaff();
  const canManage = Boolean(me?.permissions.includes("pricing.manage"));
  const [promos, products, cycles] = await Promise.all([staffCatalog<Promo[]>(`promotions${state ? `?state=${state}` : ""}`), staffCatalog<{ id: string; name: string }[]>("products"), staffCatalog<{ code: string; label: string }[]>("cycles")]);
  const fields: FieldDef[] = [
    { name: "name", label: "Name", type: "text", required: true, width: "half", hint: "Shown to customers." },
    { name: "kind", label: "How it applies", type: "select", required: true, options: [{ value: "code", label: "With a code" }, { value: "automatic", label: "Automatically" }] },
    { name: "code", label: "Code", type: "text", hint: "Code promotions only." },
    { name: "description", label: "Description", type: "text", width: "full" },
    { name: "type", label: "Discount", type: "select", required: true, options: [{ value: "percent", label: "Percentage" }, { value: "fixed", label: "Fixed amount" }] },
    { name: "value", label: "Value", type: "money", required: true, hint: "Percent (1–100) or amount." },
    { name: "currency", label: "Currency (fixed amounts)", type: "select", options: CURRENCIES },
    { name: "applies_to.products", label: "Products", type: "checkboxes", options: (products.ok ? products.data : []).map((p) => ({ value: p.id, label: p.name })), hint: "None ticked: every product." },
    { name: "applies_to.cycles", label: "Billing periods", type: "checkboxes", options: (cycles.ok ? cycles.data : []).map((c) => ({ value: c.code, label: c.label })), hint: "None ticked: every period." },
    { name: "applies_to.addons", label: "Also discount add-ons", type: "checkbox" },
    { name: "applies_to_setup", label: "Also discount setup fees", type: "checkbox" },
    { name: "first_cycle_only", label: "First payment only", type: "checkbox" },
    { name: "recurring_cycles", label: "Renewals discounted (periods)", type: "number", hint: "When not first-payment-only. Empty: for the life of the subscription." },
    { name: "min_term_months", label: "Minimum term (months)", type: "number" },
    { name: "countries", label: "Countries (ISO codes)", type: "list", placeholder: "BD, IN", hint: "Empty: everywhere." },
    { name: "max_redemptions", label: "Total uses", type: "number" },
    { name: "per_customer_limit", label: "Uses per customer", type: "number" },
    { name: "new_customers_only", label: "New customers only", type: "checkbox" },
    { name: "stackable", label: "Combines with other promotions", type: "checkbox" },
    { name: "priority", label: "Priority", type: "number" },
    { name: "starts_at", label: "Starts", type: "datetime" },
    { name: "ends_at", label: "Ends", type: "datetime" },
    { name: "active", label: "Active", type: "checkbox" },
  ];
  const tone = (p: Promo) => !p.active ? "neutral" : p.ends_at && new Date(p.ends_at) < new Date() ? "neutral" : p.starts_at && new Date(p.starts_at) > new Date() ? "info" : "success";
  const label = (p: Promo) => !p.active ? "inactive" : p.ends_at && new Date(p.ends_at) < new Date() ? "ended" : p.starts_at && new Date(p.starts_at) > new Date() ? "scheduled" : "running";

  return (
    <>
      <PageHeader title="Promotions" description="Discounts the pricing engine applies: automatic offers and codes. Only one non-combining promotion applies per order (the best one); combining promotions apply on top." />
      <nav aria-label="Filter" className="mb-4 flex flex-wrap gap-2">
        {[["", "All"], ["running", "Running"], ["scheduled", "Scheduled"], ["ended", "Ended"], ["inactive", "Inactive"]].map(([v, l]) => <Link key={v} href={v ? `?state=${v}` : "?"} aria-current={(state ?? "") === v ? "page" : undefined} className="type-label rounded-full border border-line px-3 py-1 text-ink-muted aria-[current=page]:border-primary aria-[current=page]:text-ink">{l}</Link>)}
      </nav>
      <ul className="mb-8 divide-y divide-line rounded-lg border border-line bg-surface">
        {(promos.ok ? promos.data : []).map((p) => (
          <li key={p.id} className="px-4">
            <details className="py-3">
              <summary className="flex cursor-pointer list-none flex-wrap items-center justify-between gap-2">
                <span><span className="type-label text-ink">{p.name ?? p.code}</span> <span className="type-body-sm text-ink-muted">{p.kind === "code" ? `code ${p.code}` : "automatic"} · {p.type === "percent" ? `${Number(p.value)}%` : `${p.currency} ${Number(p.value)}`} · {p.first_cycle_only ? "first payment" : p.recurring_cycles ? `${p.recurring_cycles} periods` : "every renewal"}{p.ends_at ? ` · ends ${formatDateTime(p.ends_at)}` : ""}</span></span>
                <span className="flex gap-1"><Badge tone={tone(p)}>{label(p)}</Badge>{p.stackable ? <Badge tone="outline">combines</Badge> : null}<Badge tone="neutral">{p.redemptions_count}{p.max_redemptions ? `/${p.max_redemptions}` : ""} used</Badge></span>
              </summary>
              <div className="pt-3">{canManage ? <EntityForm fields={fields} initial={{ ...p, value: String(Number(p.value)) }} path={`promotions/${p.id}`} method="PUT" danger={p.redemptions_count ? undefined : { label: "Delete", path: `promotions/${p.id}`, confirm: "Delete this promotion?" }} /> : null}</div>
            </details>
          </li>
        ))}
        {promos.ok && promos.data.length === 0 ? <li className="type-body-md p-4 text-ink-muted">No promotions.</li> : null}
      </ul>
      {canManage ? <Section title="New promotion"><EntityForm fields={fields} initial={{ kind: "code", type: "percent", first_cycle_only: true, active: true }} path="promotions" method="POST" submitLabel="Create promotion" resetOnSave /></Section> : null}
    </>
  );
}
