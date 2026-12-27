import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Reseller" };
export const dynamic = "force-dynamic";
type D = { reseller: { id: string; organization_id: string; tier: string; status: string; discount_percent: string; notes: string | null; discount_applied_at: string | null }; organization: { id: string; name: string }; customers: { id: string; name: string; status: string; live_services: number }[]; approval_required: boolean };

export default async function Reseller({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  if (!/^[0-9a-z]{26}$/.test(id)) notFound();
  await requireStaff("resellers.manage");
  const r = await backend<D>(`/staff/mgmt/resellers/${id}`, { auth: "staff" });
  if (!r.ok) return r.problem.status === 404 ? notFound() : <Unavailable detail={r.problem.detail} />;
  const { reseller: s, organization: o, customers, approval_required } = r.data;
  return (
    <>
      <PageHeader title={o.name} description={<span className="flex items-center gap-2"><Status value={s.status} />{s.tier} · {Number(s.discount_percent)}% discount</span>} action={<Link href="/admin/resellers" className="type-label text-ink-muted hover:text-ink">All resellers</Link>} />
      <Section title="Tier discount" description={`Writes contract prices for ${o.name} at ${Number(s.discount_percent)}% off the list price of every active plan and cycle. Prices someone has set by hand are never overwritten. ${s.discount_applied_at ? `Last applied ${formatDateTime(s.discount_applied_at)}.` : "Not applied yet."}`}>
        {s.status !== "active" ? <p className="type-body-sm text-ink-muted">Activate the reseller first.</p> : approval_required ? (
          <p className="type-body-sm text-ink-muted">This needs a second person’s approval. <ActionButton area="mgmt" path="approvals" body={{ action: "reseller.apply_discount", reseller_account_id: s.id }} label="Request approval" variant="primary" confirm="Ask for approval to apply the tier discount?" /> Then the approver decides under <Link className="text-primary hover:underline" href="/admin/approvals">Approvals</Link>.</p>
        ) : <ActionButton area="mgmt" path={`resellers/${s.id}/apply-discount`} label="Apply discount now" variant="primary" confirm="Apply the tier discount as contract prices now?" />}
      </Section>
      <Section title="Account"><div className="max-w-2xl"><EntityForm area="mgmt" path={`resellers/${s.id}`} method="PUT" initial={s} fields={[
        { name: "status", label: "Status", type: "select", options: ["pending", "active", "suspended"].map((v) => ({ value: v, label: v })), width: "third" },
        { name: "tier", label: "Tier", type: "select", options: ["standard", "silver", "gold", "platinum"].map((v) => ({ value: v, label: v })), width: "third" },
        { name: "discount_percent", label: "Discount %", type: "number", width: "third" }, { name: "notes", label: "Notes", type: "textarea", width: "full" },
      ]} /></div></Section>
      <Section title="Customers" description="Each customer belongs to one reseller.">
        <Table caption="Reseller customers" head={["Customer", "Status", "Live services", <span key="a" className="sr-only">Actions</span>]} empty={customers.length ? undefined : "No customers attached."}>
          {customers.map((c) => <tr key={c.id}><td><Link className="type-label text-primary hover:underline" href={`/admin/crm/${c.id}`}>{c.name}</Link></td><td><Status value={c.status} /></td><td className="tabular-nums">{c.live_services}</td><td className="text-right"><ActionButton area="mgmt" method="DELETE" path={`resellers/${s.id}/customers/${c.id}`} label="Detach" confirm={`Detach ${c.name} from this reseller?`} /></td></tr>)}
        </Table>
        <div className="mt-5 max-w-md"><EntityForm area="mgmt" path={`resellers/${s.id}/customers`} method="POST" resetOnSave submitLabel="Attach customer" fields={[{ name: "organization_id", label: "Customer organisation ID", type: "text", required: true }]} /></div>
      </Section>
    </>
  );
}
