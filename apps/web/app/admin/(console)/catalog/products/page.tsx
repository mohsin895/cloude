import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm } from "@/components/admin/EntityForm";
import { Table } from "@/components/portal/Bits";
import { staffCatalog } from "@/lib/admin/catalog";
import { getStaff } from "@/lib/auth/session";
import { productFields } from "../fields";

export const metadata: Metadata = { title: "Products" };

type Group = { id: string; slug: string; name: string; visible: boolean; products_count: number; summary: string | null; sort: number };
type Product = { id: string; slug: string; name: string; status: string; visibility: string; attribute_set: string; quote_only: boolean; plans_count: number; options_count: number; addons_count: number; product_group: { name: string } | null };

const TONE = { active: "success", draft: "warning", retired: "neutral" } as const;

export default async function ProductsPage({ searchParams }: { searchParams: Promise<{ search?: string; status?: string }> }) {
  const sp = await searchParams;
  const me = await getStaff();
  const canManage = Boolean(me?.permissions.includes("catalog.manage"));
  const q = new URLSearchParams(Object.entries(sp).filter(([, v]) => v) as [string, string][]).toString();
  const [groups, products, detail] = await Promise.all([staffCatalog<Group[]>("groups"), staffCatalog<Product[]>(`products${q ? `?${q}` : ""}`), staffCatalog<{ sets: Record<string, string> }>("attributes")]);
  const groupOptions = (groups.ok ? groups.data : []).map((g) => ({ value: g.id, label: g.name }));
  const sets = detail.ok ? ((detail.meta.sets ?? {}) as Record<string, string>) : {};

  return (
    <>
      <PageHeader title="Products & plans" description="Products are what you sell (VPS, shared hosting…); plans are the packages within each product." />
      <form method="get" className="mb-4 flex flex-wrap gap-2">
        <input type="search" name="search" defaultValue={sp.search} placeholder="Search products" aria-label="Search products" className="type-body-sm h-9 flex-1 rounded-md border border-line bg-surface px-3" />
        <select name="status" defaultValue={sp.status ?? ""} aria-label="Status" className="type-body-sm h-9 rounded-md border border-line bg-surface px-3"><option value="">All statuses</option><option value="active">Active</option><option value="draft">Draft</option><option value="retired">Retired</option></select>
        <button className="type-label h-9 rounded-md border border-line px-3">Filter</button>
      </form>
      <Table caption="Products" head={["Product", "Category", "Status", "Plans", "Options", "Add-ons"]}>
        {(products.ok ? products.data : []).map((p) => (
          <tr key={p.id}>
            <td><Link href={`/admin/catalog/products/${p.id}`} className="type-label text-ink hover:underline">{p.name}</Link><span className="type-body-sm block text-ink-muted">{p.slug} · {sets[p.attribute_set] ?? p.attribute_set}</span></td>
            <td>{p.product_group?.name ?? "—"}</td>
            <td><span className="flex flex-wrap gap-1"><Badge tone={TONE[p.status as keyof typeof TONE] ?? "neutral"}>{p.status}</Badge>{p.visibility !== "public" ? <Badge tone="outline">{p.visibility}</Badge> : null}{p.quote_only ? <Badge tone="info">quote</Badge> : null}</span></td>
            <td className="tabular-nums">{p.plans_count}</td><td className="tabular-nums">{p.options_count}</td><td className="tabular-nums">{p.addons_count}</td>
          </tr>
        ))}
      </Table>

      {canManage ? (
        <div className="mt-8 grid gap-x-6 lg:grid-cols-2">
          <Section title="New product">
            <EntityForm fields={productFields(groupOptions, sets)} initial={{ status: "draft", visibility: "public", tax_class: "standard", kind: "server", attribute_set: "server" }} path="products" method="POST" submitLabel="Create product" resetOnSave />
          </Section>
          <Section title="Categories">
            <ul className="mb-4 divide-y divide-line">
              {(groups.ok ? groups.data : []).map((g) => (
                <li key={g.id}>
                  <details className="py-2">
                    <summary className="flex cursor-pointer list-none justify-between gap-2"><span className="type-label text-ink">{g.name}</span><span className="type-body-sm text-ink-muted">{g.products_count} products{g.visible ? "" : " · hidden"}</span></summary>
                    <div className="pt-3"><EntityForm fields={GROUP_FIELDS} initial={g} path={`groups/${g.id}`} method="PUT" danger={g.products_count ? undefined : { label: "Delete", path: `groups/${g.id}`, confirm: `Delete the ${g.name} category?` }} /></div>
                  </details>
                </li>
              ))}
            </ul>
            <details><summary className="type-label cursor-pointer text-primary">Add a category</summary><div className="pt-3"><EntityForm fields={GROUP_FIELDS} initial={{ visible: true }} path="groups" method="POST" submitLabel="Add category" resetOnSave /></div></details>
          </Section>
        </div>
      ) : null}
    </>
  );
}

const GROUP_FIELDS = [
  { name: "name", label: "Name", type: "text", required: true, width: "half" },
  { name: "slug", label: "URL slug", type: "text", required: true, width: "half" },
  { name: "summary", label: "Summary", type: "text", width: "full" },
  { name: "visible", label: "Visible on the website", type: "checkbox" },
  { name: "sort", label: "Order", type: "number" },
] as const satisfies import("@/components/admin/EntityForm").FieldDef[];
