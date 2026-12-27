import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { Table } from "@/components/portal/Bits";
import { staffCatalog } from "@/lib/admin/catalog";
import { getStaff } from "@/lib/auth/session";
import { CURRENCIES } from "../fields";

export const metadata: Metadata = { title: "Cycles, regions & tax" };

type Cycle = { code: string; label: string; months: number; active: boolean; sort: number; plan_prices: number };
type Region = Record<string, unknown> & { id: string; code: string; name: string; country_codes: string[]; default_currency: string; active: boolean; plan_prices: number };
type Tax = Record<string, unknown> & { id: string; country_code: string; region: string | null; name: string; rate_percent: string; inclusive: boolean; tax_class: string | null; active: boolean; effective_from: string; effective_to: string | null };

const CYCLE_FIELDS: FieldDef[] = [{ name: "label", label: "Label", type: "text", required: true }, { name: "sort", label: "Order", type: "number" }, { name: "active", label: "Offered", type: "checkbox" }];
const REGION_FIELDS: FieldDef[] = [
  { name: "name", label: "Name", type: "text", required: true, width: "half" }, { name: "code", label: "Code", type: "text", required: true },
  { name: "default_currency", label: "Default currency", type: "select", options: CURRENCIES, required: true },
  { name: "country_codes", label: "Countries (ISO codes)", type: "list", width: "full", placeholder: "BD", hint: "A country can belong to one active region." },
  { name: "active", label: "Active", type: "checkbox" }, { name: "sort", label: "Order", type: "number" },
];
const TAX_FIELDS: FieldDef[] = [
  { name: "name", label: "Name", type: "text", required: true, placeholder: "VAT" }, { name: "country_code", label: "Country (ISO)", type: "text", required: true }, { name: "region", label: "Region / state", type: "text", hint: "Empty: whole country." },
  { name: "rate_percent", label: "Rate %", type: "money", required: true }, { name: "tax_class", label: "Tax class", type: "text", hint: "Empty: every class." }, { name: "priority", label: "Priority", type: "number" },
  { name: "effective_from", label: "From", type: "date", required: true }, { name: "effective_to", label: "Until", type: "date" },
  { name: "inclusive", label: "Prices include this tax", type: "checkbox" }, { name: "active", label: "Active", type: "checkbox" },
];

export default async function PricingSetupPage() {
  const me = await getStaff();
  const canManage = Boolean(me?.permissions.includes("pricing.manage"));
  const [cycles, regions, tax] = await Promise.all([staffCatalog<Cycle[]>("cycles"), staffCatalog<Region[]>("regions"), staffCatalog<Tax[]>("tax-rules")]);
  return (
    <>
      <PageHeader title="Cycles, regions & tax" description="The billing periods you offer, country groups with their own prices, and the tax rules the pricing engine applies by billing country." />
      <Section title="Billing periods" description="Turning a period off hides it everywhere; prices already set for it are kept.">
        <Table caption="Billing periods" head={["Period", "Months", "Current plan prices", "Status", ""]}>
          {(cycles.ok ? cycles.data : []).map((c) => (
            <tr key={c.code}>
              <td><span className="type-label text-ink">{c.label}</span><span className="type-body-sm block text-ink-muted">{c.code}</span></td><td className="tabular-nums">{c.months || "per hour"}</td><td className="tabular-nums">{c.plan_prices}</td>
              <td><Badge tone={c.active ? "success" : "neutral"}>{c.active ? "offered" : "off"}</Badge></td>
              <td className="w-[28rem]">{canManage ? <details><summary className="type-label cursor-pointer text-primary">Edit</summary><div className="pt-2"><EntityForm fields={CYCLE_FIELDS} initial={c} path={`cycles/${c.code}`} method="PUT" /></div></details> : null}</td>
            </tr>
          ))}
        </Table>
      </Section>
      <Section title="Pricing regions" description="Customers billed in these countries see the region’s prices where a plan has them, and the global price otherwise.">
        <ul className="mb-4 divide-y divide-line rounded-lg border border-line bg-surface">
          {(regions.ok ? regions.data : []).map((r) => (
            <li key={r.id} className="px-4"><details className="py-3"><summary className="flex cursor-pointer list-none justify-between gap-2"><span><span className="type-label text-ink">{r.name}</span> <span className="type-body-sm text-ink-muted">{r.country_codes.join(", ")} · {r.default_currency}</span></span><span className="type-body-sm text-ink-muted">{r.plan_prices} prices{r.active ? "" : " · inactive"}</span></summary>
              <div className="pt-3">{canManage ? <EntityForm fields={REGION_FIELDS} initial={r} path={`regions/${r.id}`} method="PUT" danger={r.plan_prices ? undefined : { label: "Delete", path: `regions/${r.id}`, confirm: `Delete ${r.name}?` }} /> : null}</div></details></li>
          ))}
        </ul>
        {canManage ? <details><summary className="type-label cursor-pointer text-primary">Add a region</summary><div className="pt-3"><EntityForm fields={REGION_FIELDS} initial={{ default_currency: "USD", active: true }} path="regions" method="POST" submitLabel="Add region" resetOnSave /></div></details> : null}
      </Section>
      <Section title="Tax rules" description="Matched by billing country, then region and tax class; the most specific rule wins. With no rule, quotes say tax is settled at checkout. Confirm rates with your tax adviser.">
        <ul className="mb-4 divide-y divide-line rounded-lg border border-line bg-surface">
          {(tax.ok ? tax.data : []).map((t) => (
            <li key={t.id} className="px-4"><details className="py-3"><summary className="flex cursor-pointer list-none justify-between gap-2"><span><span className="type-label text-ink">{t.name} {Number(t.rate_percent)}%</span> <span className="type-body-sm text-ink-muted">{t.country_code}{t.region ? ` · ${t.region}` : ""}{t.tax_class ? ` · class ${t.tax_class}` : ""}{t.inclusive ? " · included in prices" : ""}</span></span><Badge tone={t.active ? "success" : "neutral"}>{t.active ? "active" : "inactive"}</Badge></summary>
              <div className="pt-3">{canManage ? <EntityForm fields={TAX_FIELDS} initial={{ ...t, rate_percent: String(Number(t.rate_percent)) }} path={`tax-rules/${t.id}`} method="PUT" danger={{ label: "Delete", path: `tax-rules/${t.id}`, confirm: "Delete this tax rule?" }} /> : null}</div></details></li>
          ))}
        </ul>
        {canManage ? <details><summary className="type-label cursor-pointer text-primary">Add a tax rule</summary><div className="pt-3"><EntityForm fields={TAX_FIELDS} initial={{ active: true, inclusive: false }} path="tax-rules" method="POST" submitLabel="Add tax rule" resetOnSave /></div></details> : null}
      </Section>
    </>
  );
}
