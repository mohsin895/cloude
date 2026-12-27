import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { Back, Table } from "@/components/portal/Bits";
import { staffCatalog } from "@/lib/admin/catalog";
import { getStaff } from "@/lib/auth/session";
import { PLAN_FIELDS, priceRowFields, productFields } from "../../fields";

export const metadata: Metadata = { title: "Product" };

type Detail = {
  product: Record<string, unknown> & { id: string; name: string; slug: string; attribute_set: string; addons: { id: string; slug: string; name: string }[] };
  plans: (Record<string, unknown> & { id: string; name: string; slug: string; status: string; visibility: string; availability: string; price_count: number; locations: { code: string; status: string }[] })[];
  sets: Record<string, string>;
};
type Opt = Record<string, unknown> & { id: string; key: string; label: string; type: string; active: boolean; values: (Record<string, unknown> & { prices: unknown[] })[] };

export default async function ProductPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  const me = await getStaff();
  const canManage = Boolean(me?.permissions.includes("catalog.manage"));
  const [res, opts, groups, cycles] = await Promise.all([staffCatalog<Detail>(`products/${id}`), staffCatalog<Opt[]>(`products/${id}/options`), staffCatalog<{ id: string; name: string }[]>("groups"), staffCatalog<{ code: string; label: string }[]>("cycles")]);
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="type-body-md text-ink-muted">{res.problem.detail}</p>; }
  const { product, plans, sets } = res.data;
  const cycleOptions = (cycles.ok ? cycles.data : []).map((c) => ({ value: c.code, label: c.label }));
  const optionFields: FieldDef[] = [
    { name: "label", label: "Label", type: "text", required: true, width: "half" },
    { name: "key", label: "Key", type: "text", required: true, hint: "Used in the API, e.g. extra_ipv4.", width: "half" },
    { name: "type", label: "Type", type: "select", required: true, options: [{ value: "select", label: "Choose one" }, { value: "quantity", label: "Quantity" }, { value: "boolean", label: "Yes / no" }] },
    { name: "required", label: "Required", type: "checkbox" },
    { name: "active", label: "Offered", type: "checkbox" },
    { name: "unit", label: "Unit (quantity)", type: "text" },
    { name: "min_quantity", label: "Minimum (quantity)", type: "number" },
    { name: "max_quantity", label: "Maximum (quantity)", type: "number" },
    { name: "description", label: "Help text", type: "text", width: "full" },
    { name: "plan_ids", label: "Only for these plans", type: "checkboxes", options: plans.map((p) => ({ value: p.id, label: p.name })), hint: "Leave all unticked to offer it with every plan." },
    { name: "values", label: "Values", type: "rows", addLabel: "Add value", hint: "Quantity and yes/no options have exactly one value, which carries the price per unit. A value without prices is included free.", fields: [
      { name: "label", label: "Label", type: "text", required: true, width: "third" },
      { name: "value", label: "Value", type: "text", required: true, width: "third" },
      { name: "is_default", label: "Default", type: "checkbox", width: "third" },
      { name: "prices", label: "Prices", type: "rows", addLabel: "Add price", fields: priceRowFields(cycleOptions) },
    ] },
  ];

  return (
    <>
      <Back href="/admin/catalog/products" label="Products & plans" />
      <PageHeader title={product.name} description={<span>{product.slug} · {sets[product.attribute_set] ?? product.attribute_set} · <Link className="text-primary hover:underline" href={`/order/${product.slug}/${plans[0]?.slug ?? ""}`}>View on the website</Link></span>} />

      <Section title="Plans" description="Open a plan to edit its specifications, prices, locations and capacity needs.">
        <Table caption="Plans" head={["Plan", "Status", "Availability", "Current prices", "Locations"]}>
          {plans.map((p) => (
            <tr key={p.id}>
              <td><Link href={`/admin/catalog/plans/${p.id}`} className="type-label text-ink hover:underline">{p.name}</Link><span className="type-body-sm block text-ink-muted">{p.slug}</span></td>
              <td><span className="flex flex-wrap gap-1"><Badge tone={p.status === "active" ? "success" : p.status === "draft" ? "warning" : "neutral"}>{p.status}</Badge>{p.visibility !== "public" ? <Badge tone="outline">{p.visibility}</Badge> : null}</span></td>
              <td>{p.availability}</td>
              <td className="tabular-nums">{p.price_count ? p.price_count : <span className="text-danger">None</span>}</td>
              <td className="type-body-sm">{p.locations.map((l) => `${l.code.toUpperCase()}${l.status !== "available" ? ` (${l.status.replace("_", " ")})` : ""}`).join(", ") || "—"}</td>
            </tr>
          ))}
        </Table>
        {canManage ? <details className="mt-4"><summary className="type-label cursor-pointer text-primary">Add a plan</summary><div className="pt-3"><EntityForm fields={PLAN_FIELDS} initial={{ status: "draft", visibility: "public", availability: "available" }} extra={{ product_id: product.id }} path="plans" method="POST" submitLabel="Create plan" resetOnSave /></div></details> : null}
      </Section>

      <Section title="Configurable options" description="Choices customers make in the configuration wizard, such as operating system, management level or extra IP addresses.">
        <ul className="mb-4 divide-y divide-line">
          {(opts.ok ? opts.data : []).map((o) => (
            <li key={o.id}>
              <details className="py-3">
                <summary className="flex cursor-pointer list-none flex-wrap justify-between gap-2"><span className="type-label text-ink">{o.label} <span className="type-body-sm text-ink-muted">({o.key})</span></span><span className="type-body-sm text-ink-muted">{o.type} · {o.values.length} value{o.values.length === 1 ? "" : "s"}{o.active ? "" : " · not offered"}</span></summary>
                <div className="pt-3">{canManage ? <EntityForm fields={optionFields} initial={o} path={`options/${o.id}`} method="PUT" danger={{ label: "Delete option", path: `options/${o.id}`, confirm: `Delete ${o.label}? Customers will no longer see it.` }} /> : <pre className="type-mono-sm overflow-auto">{JSON.stringify(o.values, null, 2)}</pre>}</div>
              </details>
            </li>
          ))}
          {opts.ok && opts.data.length === 0 ? <li className="type-body-md py-2 text-ink-muted">No options.</li> : null}
        </ul>
        {canManage ? <details><summary className="type-label cursor-pointer text-primary">Add an option</summary><div className="pt-3"><EntityForm fields={optionFields} initial={{ type: "select", active: true, values: [{ label: "", value: "" }] }} extra={{ product_id: product.id }} path="options" method="POST" submitLabel="Create option" resetOnSave /></div></details> : null}
      </Section>

      <Section title="Add-ons offered" action={<Link href="/admin/catalog/addons" className="type-label text-primary hover:underline">Manage add-ons</Link>}>
        {product.addons.length ? <ul className="flex flex-wrap gap-2">{product.addons.map((a) => <li key={a.id}><Badge tone="outline">{a.name}</Badge></li>)}</ul> : <p className="type-body-md text-ink-muted">None. Link add-ons to this product on the Add-ons page.</p>}
      </Section>

      <Section title="Product details">
        {canManage ? <EntityForm fields={productFields((groups.ok ? groups.data : []).map((g) => ({ value: g.id, label: g.name })), sets)} initial={product} path={`products/${product.id}`} method="PUT" /> : <p className="type-body-md text-ink-muted">You can view this product but not change it.</p>}
      </Section>
    </>
  );
}
