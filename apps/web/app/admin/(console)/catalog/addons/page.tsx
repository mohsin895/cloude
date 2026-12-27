import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { staffCatalog } from "@/lib/admin/catalog";
import { getStaff } from "@/lib/auth/session";
import { STATUS, VISIBILITY, priceRowFields } from "../fields";

export const metadata: Metadata = { title: "Add-ons" };

type Addon = Record<string, unknown> & { id: string; name: string; slug: string; billing: string; status: string; products: { id: string; name: string }[]; prices: { cycle: string | null; currency: string; amount: string }[] };

export default async function AddonsPage() {
  const me = await getStaff();
  const canManage = Boolean(me?.permissions.includes("catalog.manage"));
  const [addons, products, cycles] = await Promise.all([staffCatalog<Addon[]>("addons"), staffCatalog<{ id: string; name: string }[]>("products"), staffCatalog<{ code: string; label: string }[]>("cycles")]);
  const fields: FieldDef[] = [
    { name: "name", label: "Name", type: "text", required: true, width: "half" },
    { name: "slug", label: "Slug", type: "text", required: true, width: "half" },
    { name: "description", label: "Description", type: "text", width: "full" },
    { name: "billing", label: "Billing", type: "select", required: true, options: [{ value: "recurring", label: "Recurring" }, { value: "one_time", label: "One-time" }] },
    { name: "status", label: "Status", type: "select", required: true, options: STATUS },
    { name: "visibility", label: "Visibility", type: "select", required: true, options: VISIBILITY },
    { name: "max_quantity", label: "Max per order", type: "number", required: true },
    { name: "tax_class", label: "Tax class", type: "text", required: true },
    { name: "sort", label: "Order", type: "number" },
    { name: "product_ids", label: "Offered with", type: "checkboxes", options: (products.ok ? products.data : []).map((p) => ({ value: p.id, label: p.name })) },
    { name: "prices", label: "Prices", type: "rows", addLabel: "Add price", hint: "Recurring add-ons: one row per billing period and currency. One-time add-ons: one row per currency with no billing period.",
      fields: priceRowFields((cycles.ok ? cycles.data : []).map((c) => ({ value: c.code, label: c.label })), true) },
  ];
  return (
    <>
      <PageHeader title="Add-ons" description="Extras customers can add in the configuration wizard, billed with the service or once." />
      <ul className="mb-8 divide-y divide-line rounded-lg border border-line bg-surface">
        {(addons.ok ? addons.data : []).map((a) => (
          <li key={a.id} className="px-4">
            <details className="py-3">
              <summary className="flex cursor-pointer list-none flex-wrap items-center justify-between gap-2">
                <span><span className="type-label text-ink">{a.name}</span> <span className="type-body-sm text-ink-muted">{a.billing === "one_time" ? "one-time" : "recurring"} · {a.products.map((p) => p.name).join(", ") || "not offered with any product"}</span></span>
                <span className="flex gap-1"><Badge tone={a.status === "active" ? "success" : "neutral"}>{a.status}</Badge><Badge tone="outline">{a.prices.length} prices</Badge></span>
              </summary>
              <div className="pt-3">{canManage ? <EntityForm fields={fields} initial={{ ...a, product_ids: a.products.map((p) => p.id) }} path={`addons/${a.id}`} method="PUT" danger={{ label: "Delete", path: `addons/${a.id}`, confirm: `Delete ${a.name}?` }} /> : null}</div>
            </details>
          </li>
        ))}
      </ul>
      {canManage ? <Section title="New add-on"><EntityForm fields={fields} initial={{ billing: "recurring", status: "draft", visibility: "public", max_quantity: 1, tax_class: "standard" }} path="addons" method="POST" submitLabel="Create add-on" resetOnSave /></Section> : null}
    </>
  );
}
