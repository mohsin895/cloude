import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { staffCatalog } from "@/lib/admin/catalog";
import { getStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Attributes" };

type Attr = Record<string, unknown> & { id: string; attribute_set: string; key: string; label: string; data_type: string; unit: string | null; values_count: number; filterable: boolean; highlight: boolean };

const EDIT: FieldDef[] = [
  { name: "label", label: "Label", type: "text", required: true, width: "half" },
  { name: "unit", label: "Unit", type: "text", placeholder: "GB, TB, Gbps…" },
  { name: "sort", label: "Order", type: "number" },
  { name: "options", label: "Allowed values (choice lists)", type: "list", width: "full" },
  { name: "help", label: "Help text", type: "text", width: "full" },
  { name: "highlight", label: "Show on plan cards", type: "checkbox" },
  { name: "comparable", label: "Show in comparisons", type: "checkbox" },
  { name: "filterable", label: "Use as a search filter", type: "checkbox" },
];

export default async function AttributesPage() {
  const me = await getStaff();
  const canManage = Boolean(me?.permissions.includes("catalog.manage"));
  const res = await staffCatalog<Attr[]>("attributes");
  const sets = res.ok ? ((res.meta.sets ?? {}) as Record<string, string>) : {};
  const bySet = Object.keys(sets).map((s) => [s, (res.ok ? res.data : []).filter((a) => a.attribute_set === s)] as const);
  const create: FieldDef[] = [
    { name: "attribute_set", label: "Product type", type: "select", required: true, options: Object.entries(sets).map(([value, label]) => ({ value, label })) },
    { name: "key", label: "Key", type: "text", required: true, hint: "e.g. ram, gpu_model" },
    { name: "data_type", label: "Type", type: "select", required: true, options: ["integer", "decimal", "text", "boolean", "enum", "list"].map((v) => ({ value: v, label: v === "enum" ? "choice" : v })) },
    ...EDIT,
  ];
  return (
    <>
      <PageHeader title="Package attributes" description="The specifications each type of product can describe. Plan values are typed by these definitions, so comparison, filters and recommendations stay consistent." />
      {bySet.map(([set, attrs]) => attrs.length ? (
        <Section key={set} title={sets[set]}>
          <ul className="divide-y divide-line rounded-lg border border-line bg-surface">
            {attrs.map((a) => (
              <li key={a.id} className="px-4">
                <details className="py-2">
                  <summary className="flex cursor-pointer list-none flex-wrap justify-between gap-2"><span><span className="type-label text-ink">{a.label}</span> <span className="type-body-sm text-ink-muted">{a.key} · {a.data_type}{a.unit ? ` · ${a.unit}` : ""}</span></span>
                    <span className="flex gap-1">{a.highlight ? <Badge tone="primary">card</Badge> : null}{a.filterable ? <Badge tone="outline">filter</Badge> : null}<Badge tone="neutral">{a.values_count} plans</Badge></span></summary>
                  <div className="pt-3">{canManage ? <EntityForm fields={EDIT} initial={a} path={`attributes/${a.id}`} method="PUT" danger={a.values_count ? undefined : { label: "Delete", path: `attributes/${a.id}`, confirm: `Delete ${a.label}?` }} /> : null}</div>
                </details>
              </li>
            ))}
          </ul>
        </Section>
      ) : null)}
      {canManage ? <Section title="New attribute"><EntityForm fields={create} initial={{ attribute_set: "server", data_type: "integer", comparable: true }} path="attributes" method="POST" submitLabel="Create attribute" resetOnSave /></Section> : null}
    </>
  );
}
