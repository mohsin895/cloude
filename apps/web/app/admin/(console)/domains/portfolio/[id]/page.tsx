import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { Back, KeyValues, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { ACTION_LABEL, type DomainOp, type Registrar, type StaffDomain } from "@/lib/domains/staff";

export const metadata: Metadata = { title: "Domain" };
export const dynamic = "force-dynamic";

type Detail = StaffDomain & { nameservers: string[]; capabilities: Record<string, boolean>; tld: string; contacts: { role: string; name: string; email: string; country_code: string }[]; operations: DomainOp[]; zone: { id: string; status: string } | null;
  transfer: { ref: string | null; state: string | null; message: string | null } };

export default async function StaffDomainPage({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("services.view");
  const { id } = await params;
  const [res, regs] = await Promise.all([backend<Detail>(`/staff/domains/domains/${id}`, { auth: "staff" }), backend<Registrar[]>("/staff/domains/registrars", { auth: "staff" })]);
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const d = res.data;
  const act = me.permissions.includes("domains.manage");
  const caps = d.capabilities ?? {};
  const live = ["active", "expiring"].includes(d.status);
  return (
    <>
      <Back href="/admin/domains/portfolio" label="All domains" />
      <PageHeader title={d.fqdn} description={<span className="inline-flex items-center gap-2"><Status value={d.status} />{d.organization_name}</span>} />
      <div className="grid gap-x-6 lg:grid-cols-2">
        <Section title="Registrar view">
          <KeyValues items={[["Registrar", d.registrar ?? "None (not managed)"], ["State at registrar", d.registrar_state ?? "—"], ["Last synced", d.registrar_synced_at ? formatDateTime(d.registrar_synced_at) : "Never"], ["Sync error", d.sync_error ?? "—"],
            ["Registered", formatDate(d.registered_at)], ["Expires", formatDate(d.expires_at)], ["Lock", d.locked ? "Locked" : "Unlocked"], ["Privacy", d.privacy ? "On" : "Off"], ["DNSSEC", d.dnssec ? "On" : "Off"], ["Name servers", d.nameservers.join(", ") || "—"],
            ["Transfer", d.transfer.state ? `${d.transfer.state}${d.transfer.message ? ` (${d.transfer.message})` : ""}` : "—"]]} />
          {act ? <div className="mt-4 flex flex-wrap gap-2">
            <ActionButton area="domains" path={`domains/${d.id}/actions/sync`} label="Sync from registrar" variant="secondary" />
            {live && caps.lock ? <ActionButton area="domains" path={`domains/${d.id}/actions/lock`} body={{ value: !d.locked }} label={d.locked ? "Unlock" : "Lock"} /> : null}
            {live && caps.privacy ? <ActionButton area="domains" path={`domains/${d.id}/actions/privacy`} body={{ value: !d.privacy }} label={d.privacy ? "Privacy off" : "Privacy on"} /> : null}
          </div> : null}
        </Section>
        <Section title="Contacts">
          <Table caption="Contacts" head={["Role", "Name", "Email", "Country"]} empty="No contacts.">
            {d.contacts.map((c) => <tr key={c.role}><td className="capitalize">{c.role}</td><td>{c.name}</td><td>{c.email}</td><td>{c.country_code}</td></tr>)}
          </Table>
          {d.zone ? <p className="type-body-sm mt-3 text-ink-muted">DNS zone: {d.zone.status}</p> : null}
        </Section>
      </div>
      {act && !d.registrar_account_id && regs.ok ? (
        <Section title="Adopt into a registrar account" description="Use this for a domain that is already registered at the registrar account. The next sync reads its real state; nothing is changed there.">
          <EntityForm area="domains" path={`domains/${d.id}/adopt`} method="POST" submitLabel="Adopt and sync" fields={[{ name: "registrar_account_id", label: "Registrar account", type: "select", required: true, options: regs.data.map((r) => ({ value: r.id, label: r.label })) }]} />
        </Section>
      ) : null}
      <Section title="Recent operations">
        <Table caption="Domain operations" head={["When", "Change", "Status"]} empty="Nothing yet.">
          {d.operations.map((o) => <tr key={o.id}><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td><Link href={`/admin/domains/operations/${o.id}`} className="text-primary underline">{ACTION_LABEL[o.action] ?? o.action}</Link></td><td><Status value={o.status} />{o.error ? <span className="type-body-sm block text-danger">{o.error}</span> : null}</td></tr>)}
        </Table>
      </Section>
    </>
  );
}
