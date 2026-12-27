import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { Table } from "@/components/portal/Bits";
import { staffCatalog } from "@/lib/admin/catalog";
import { formatDate } from "@/lib/auth/format";
import { getStaff } from "@/lib/auth/session";
import { CURRENCIES } from "../fields";

export const metadata: Metadata = { title: "Contract prices" };

type Row = { id: string; organization: string; product: string; plan: string; cycle: string; currency: string; amount: string; setup_fee: string; starts_at: string; ends_at: string | null; note: string | null };

export default async function ContractPricesPage() {
  const me = await getStaff();
  const canManage = Boolean(me?.permissions.includes("pricing.manage"));
  const [rows, products, cycles] = await Promise.all([staffCatalog<Row[]>("contract-prices"), staffCatalog<{ id: string; name: string }[]>("products?status=active"), staffCatalog<{ code: string; label: string }[]>("cycles")]);
  const planOptions: { value: string; label: string }[] = [];
  for (const p of products.ok ? products.data : []) {
    const d = await staffCatalog<{ plans: { id: string; name: string }[] }>(`products/${p.id}`);
    if (d.ok) planOptions.push(...d.data.plans.map((pl) => ({ value: pl.id, label: `${p.name} — ${pl.name}` })));
  }
  const fields: FieldDef[] = [
    { name: "organization_id", label: "Organisation ID", type: "text", required: true, hint: "From the customer’s organisation page." },
    { name: "plan_id", label: "Plan", type: "select", required: true, options: planOptions, width: "half" },
    { name: "cycle", label: "Billing period", type: "select", required: true, options: (cycles.ok ? cycles.data : []).map((c) => ({ value: c.code, label: c.label })) },
    { name: "currency", label: "Currency", type: "select", required: true, options: CURRENCIES },
    { name: "amount", label: "Contract price", type: "money", required: true }, { name: "setup_fee", label: "Setup fee", type: "money" },
    { name: "starts_at", label: "Starts", type: "datetime", required: true }, { name: "ends_at", label: "Ends", type: "datetime" },
    { name: "note", label: "Note", type: "text", width: "full", placeholder: "Contract reference" },
  ];
  return (
    <>
      <PageHeader title="Contract prices" description="Enterprise pricing for one organisation. While in effect it replaces the list price for that plan, billing period and currency, and promotions do not stack on it." />
      <Table caption="Contract prices" head={["Organisation", "Plan", "Price", "Period", ""]}>
        {(rows.ok ? rows.data : []).map((r) => (
          <tr key={r.id}>
            <td>{r.organization}{r.note ? <span className="type-body-sm block text-ink-muted">{r.note}</span> : null}</td><td>{r.product} — {r.plan}</td>
            <td className="tabular-nums">{r.currency} {Number(r.amount)} / {r.cycle}{Number(r.setup_fee) ? <span className="type-body-sm block text-ink-muted">+ {Number(r.setup_fee)} setup</span> : null}</td>
            <td className="type-body-sm">{formatDate(r.starts_at)} – {r.ends_at ? formatDate(r.ends_at) : "open"}</td>
            <td className="w-96">{canManage ? <details><summary className="type-label cursor-pointer text-primary">Edit</summary><div className="pt-2"><EntityForm fields={fields.filter((f) => !["organization_id", "plan_id", "cycle", "currency"].includes(f.name))} initial={r} path={`contract-prices/${r.id}`} method="PUT" danger={{ label: "Delete", path: `contract-prices/${r.id}`, confirm: "Delete this contract price?" }} /></div></details> : null}</td>
          </tr>
        ))}
      </Table>
      {canManage ? <div className="mt-8"><Section title="New contract price"><EntityForm fields={fields} initial={{ currency: "BDT", cycle: "monthly" }} path="contract-prices" method="POST" submitLabel="Add contract price" resetOnSave /></Section></div> : null}
    </>
  );
}
