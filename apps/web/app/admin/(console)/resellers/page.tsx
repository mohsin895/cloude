import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm } from "@/components/admin/EntityForm";
import { Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Resellers" };
export const dynamic = "force-dynamic";
type Row = { id: string; organization_id: string; organization: string; tier: string; status: string; discount_percent: string; customers: number; tier_prices: number; discount_applied_at: string | null };

export default async function Resellers() {
  await requireStaff("resellers.manage");
  const r = await backend<{ resellers: Row[]; approval_required: boolean }>("/staff/mgmt/resellers", { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <>
      <PageHeader title="Resellers" description="A reseller is an organisation that buys for its own customers. The tier discount is applied as ordinary contract prices for that organisation, so invoices and checkout need no special case." />
      <Table caption="Resellers" head={["Reseller", "Tier", "Status", "Discount", "Customers", "Contract prices set"]} empty={r.data.resellers.length ? undefined : "No resellers yet."}>
        {r.data.resellers.map((x) => <tr key={x.id}><td><Link className="type-label text-primary hover:underline" href={`/admin/resellers/${x.id}`}>{x.organization}</Link></td><td>{x.tier}</td><td><Status value={x.status} /></td><td className="tabular-nums">{Number(x.discount_percent)}%</td><td className="tabular-nums">{x.customers}</td><td className="tabular-nums">{x.tier_prices}</td></tr>)}
      </Table>
      <div className="mt-8"><Section title="Add a reseller" description="Starts as pending. Activate it, then apply the discount.">
        <div className="max-w-2xl"><EntityForm area="mgmt" path="resellers" method="POST" resetOnSave submitLabel="Add reseller" fields={[
          { name: "organization_id", label: "Organisation ID", type: "text", required: true, width: "half" },
          { name: "tier", label: "Tier", type: "select", required: true, options: ["standard", "silver", "gold", "platinum"].map((v) => ({ value: v, label: v })), width: "third" },
          { name: "discount_percent", label: "Discount %", type: "number", required: true, hint: "0–60", width: "third" },
          { name: "notes", label: "Notes", type: "textarea", width: "full" },
        ]} /></div>
      </Section></div>
    </>
  );
}
