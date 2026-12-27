import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { Back, Table } from "@/components/portal/Bits";
import { staffCatalog } from "@/lib/admin/catalog";
import { formatDateTime } from "@/lib/auth/format";
import { getStaff } from "@/lib/auth/session";
import { CURRENCIES, PLAN_FIELDS } from "../../fields";
import { AttributesForm, LocationsForm, RequirementsForm } from "./PlanForms";

export const metadata: Metadata = { title: "Plan" };

type PriceRow = { id: string; cycle: string; currency: string; pricing_region_id: string | null; amount: string; setup_fee: string; regular_amount: string | null; label: string | null; effective_from: string; effective_to: string | null; promotional: boolean; state: "current" | "scheduled" | "ended" };
type PlanDetail = {
  plan: Record<string, unknown> & { id: string; name: string; slug: string; product: { id: string; name: string; slug: string; attribute_set: string } };
  attributes: { definition: { id: string; key: string; label: string; data_type: string; unit: string | null; options: string[] | null; help: string | null }; value: null | { value_number: string | null; value_text: string | null; value_bool: boolean | null; value_list: string[] | null; unlimited: boolean; display: string | null } }[];
  prices: PriceRow[]; regions: { id: string; code: string; name: string }[]; cycles: { code: string; label: string; active: boolean }[];
  locations: { id: string; code: string; city: string; country_code: string; location_status: string; status: string | null }[];
  availability: { code: string; city: string; status: string; capacity: string; free_instances: number | null }[];
  requirements: { resource: string; units: number }[]; resources: string[];
};

const dec = (v: string | null) => (v === null ? null : Number(v).toFixed(2));
const STATE_TONE = { current: "success", scheduled: "info", ended: "neutral" } as const;
const CAP_LABEL: Record<string, string> = { not_tracked: "Capacity not tracked", unverified: "No pool recorded here — confirmed before provisioning", ok: "Capacity recorded", insufficient: "Out of capacity" };

export default async function PlanPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  const me = await getStaff();
  const can = (p: string) => Boolean(me?.permissions.includes(p));
  const res = await staffCatalog<PlanDetail>(`plans/${id}`);
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="type-body-md text-ink-muted">{res.problem.detail}</p>; }
  const d = res.data;
  const cycles = d.cycles.map((c) => ({ value: c.code, label: c.label + (c.active ? "" : " (inactive)") }));
  const regions = d.regions.map((r) => ({ value: r.id, label: r.name }));
  const regionName = Object.fromEntries(d.regions.map((r) => [r.id, r.name]));
  const priceFields: FieldDef[] = [
    { name: "cycle", label: "Billing period", type: "select", options: cycles, required: true },
    { name: "currency", label: "Currency", type: "select", options: CURRENCIES, required: true },
    { name: "pricing_region_id", label: "Region", type: "select", options: regions, empty: "All customers" },
    { name: "amount", label: "Price", type: "money", required: true },
    { name: "setup_fee", label: "Setup fee", type: "money" },
    { name: "effective_from", label: "Starts", type: "datetime", hint: "Empty means now." },
  ];
  const promoFields: FieldDef[] = [
    ...priceFields.slice(0, 3),
    { name: "amount", label: "Offer price", type: "money", required: true },
    { name: "regular_amount", label: "Regular price (shown crossed out)", type: "money", required: true },
    { name: "setup_fee", label: "Setup fee", type: "money" },
    { name: "label", label: "Offer name", type: "text", placeholder: "e.g. Launch offer" },
    { name: "effective_from", label: "Starts", type: "datetime", hint: "Empty means now." },
    { name: "effective_to", label: "Ends", type: "datetime", required: true },
  ];

  return (
    <>
      <Back href={`/admin/catalog/products/${d.plan.product.id}`} label={d.plan.product.name} />
      <PageHeader title={`${d.plan.product.name} — ${d.plan.name}`} description={<Link className="text-primary hover:underline" href={`/order/${d.plan.product.slug}/${d.plan.slug}`}>Open in the configuration wizard</Link>} />

      <Section title="Package attributes" description="Typed specifications used for plan cards, comparison, search filters and recommendations.">
        <AttributesForm planId={d.plan.id} rows={d.attributes} canManage={can("catalog.manage")} />
      </Section>

      <Section title="Prices" description="Prices are never edited after they take effect: setting a new price ends the current one, so existing subscriptions keep the price they were sold at. A promotional price runs for a set period on top of the regular price.">
        <Table caption="Price history" head={["Period", "Currency", "Region", "Price", "Setup", "In effect", "", ""]}>
          {d.prices.map((p) => (
            <tr key={p.id} className={p.state === "ended" ? "opacity-60" : ""}>
              <td>{d.cycles.find((c) => c.code === p.cycle)?.label ?? p.cycle}</td>
              <td>{p.currency}</td>
              <td>{p.pricing_region_id ? regionName[p.pricing_region_id] : "All"}</td>
              <td className="tabular-nums">{dec(p.amount)}{p.regular_amount ? <s className="ml-2 text-ink-subtle">{dec(p.regular_amount)}</s> : null}{p.label ? <span className="type-body-sm block text-ink-muted">{p.label}</span> : null}</td>
              <td className="tabular-nums">{dec(p.setup_fee)}</td>
              <td className="type-body-sm whitespace-nowrap">{formatDateTime(p.effective_from)}<span className="block text-ink-muted">{p.effective_to ? `until ${formatDateTime(p.effective_to)}` : "open-ended"}</span></td>
              <td><span className="flex gap-1"><Badge tone={STATE_TONE[p.state]}>{p.state}</Badge>{p.promotional ? <Badge tone="primary">offer</Badge> : null}</span></td>
              <td>
                {can("pricing.manage") && p.state === "scheduled" ? <ActionButton path={`plans/${d.plan.id}/prices/${p.id}`} method="DELETE" label="Delete" confirm="Delete this scheduled price?" className="text-danger" /> : null}
                {can("pricing.manage") && p.state === "current" && p.promotional ? <ActionButton path={`plans/${d.plan.id}/prices/${p.id}/end`} label="End now" confirm="End this offer now? The regular price applies straight away." /> : null}
              </td>
            </tr>
          ))}
        </Table>
        {can("pricing.manage") ? (
          <div className="mt-6 grid gap-x-6 lg:grid-cols-2">
            <div className="rounded-lg border border-line p-4"><h3 className="type-heading-sm mb-3 text-ink">Set a price</h3><EntityForm fields={priceFields} initial={{ currency: "BDT", cycle: "monthly" }} path={`plans/${d.plan.id}/prices`} method="POST" submitLabel="Set price" resetOnSave /></div>
            <div className="rounded-lg border border-line p-4"><h3 className="type-heading-sm mb-3 text-ink">Promotional price</h3><EntityForm fields={promoFields} initial={{ currency: "BDT", cycle: "monthly" }} path={`plans/${d.plan.id}/prices`} method="POST" submitLabel="Schedule offer" resetOnSave /></div>
          </div>
        ) : null}
      </Section>

      <Section title="Locations & availability" description="Where customers can order this plan. Capacity comes only from pools your team records on the Capacity page.">
        <ul className="type-body-sm mb-4 flex flex-col gap-1">
          {d.availability.map((a) => <li key={a.code}><span className="type-label text-ink">{a.city}</span>: {a.status.replace("_", " ")} · {CAP_LABEL[a.capacity]}{a.free_instances !== null ? ` · room for ${a.free_instances}` : ""}</li>)}
          {d.availability.length === 0 ? <li className="text-ink-muted">Not offered in any location.</li> : null}
        </ul>
        <LocationsForm planId={d.plan.id} locations={d.locations} canManage={can("capacity.manage")} />
      </Section>

      <Section title="Capacity needs" description="Resources one instance of this plan uses from a location’s capacity pools (for example 4 vcpu and 8 ram_gb). Leave empty if capacity is not tracked for this plan.">
        <RequirementsForm planId={d.plan.id} requirements={d.requirements} resources={d.resources} canManage={can("capacity.manage")} />
      </Section>

      <Section title="Plan details">
        {can("catalog.manage") ? <EntityForm fields={PLAN_FIELDS} initial={d.plan} path={`plans/${d.plan.id}`} method="PUT" /> : <p className="type-body-md text-ink-muted">You can view this plan but not change it.</p>}
      </Section>
    </>
  );
}
