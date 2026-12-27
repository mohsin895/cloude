import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton } from "@/components/admin/EntityForm";
import { Back, KeyValues, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { megabytes } from "@/lib/portal/format";
import { MAIL_ACTION, type StaffMailbox, type StaffMailDomain, type StaffMailOp } from "@/lib/email/staff";

export const metadata: Metadata = { title: "Email domain" };
export const dynamic = "force-dynamic";

type Detail = StaffMailDomain & { provider_error: string | null; mailboxes_list: StaffMailbox[]; operations: StaffMailOp[]; entitlements: { package: { name: string } | null; usage: { mailboxes: number; domains: number; allocated_mb: number } } };

export default async function StaffMailDomain({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("services.view");
  const { id } = await params;
  const res = await backend<Detail>(`/staff/email/domains/${id}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const d = res.data;
  const act = me.permissions.includes("domains.manage");
  return (
    <>
      <Back href="/admin/email/domains" label="Email domains" />
      <PageHeader title={d.domain} description={<span className="inline-flex items-center gap-2"><Status value={d.ownership === "verified" ? d.status : "needs_verification"} />{d.organization_name}</span>} />
      {d.provider_error ? <p role="alert" className="mb-4 text-danger">Platform error: {d.provider_error}</p> : null}
      <Section title="Details" action={act ? <span className="flex gap-2"><ActionButton area="email" path={`domains/${d.id}/actions/check`} label="Check DNS" variant="secondary" /><ActionButton area="email" path={`domains/${d.id}/actions/sync`} label="Refresh from platform" variant="secondary" />
        {d.ownership === "verified" ? <ActionButton area="email" path={`domains/${d.id}/actions/provision`} label="Set up on platform" variant="secondary" confirm="Create this domain on the mail platform now?" /> : null}</span> : null}>
        <KeyValues items={[["Platform", d.account ?? "Not attached"], ["Platform state", d.provider_state], ["Last synced", d.provider_synced_at ? formatDateTime(d.provider_synced_at) : "Never"], ["DNS checked", d.dns_checked_at ? formatDateTime(d.dns_checked_at) : "Never"],
          ["Package", d.entitlements.package?.name ?? "None"], ["Usage", `${d.entitlements.usage.mailboxes} mailboxes · ${megabytes(d.entitlements.usage.allocated_mb)} handed out`], ["Queue", d.queue_size ?? "—"], ["Held mail", d.quarantine_count ?? "—"]]} />
      </Section>
      <Section title="Mailboxes">
        <Table caption="Mailboxes" head={["Address", "Storage", "Status", ""]} empty="No mailboxes.">
          {d.mailboxes_list.map((b) => (
            <tr key={b.id}><td className="type-mono-sm">{b.address}</td><td>{b.used_mb !== null ? `${megabytes(b.used_mb)} of ${megabytes(b.quota_mb)}` : megabytes(b.quota_mb)}</td>
              <td><Status value={b.status} />{b.error ? <span className="type-body-sm block text-danger">{b.error}</span> : null}</td>
              <td>{act && ["active", "suspended"].includes(b.status) ? <span className="flex gap-2">
                <ActionButton area="email" path={`mailboxes/${b.id}/actions/${b.status === "active" ? "suspend" : "unsuspend"}`} label={b.status === "active" ? "Suspend" : "Reactivate"} confirm={b.status === "active" ? `Suspend ${b.address}?` : undefined} variant="secondary" />
                <ActionButton area="email" path={`mailboxes/${b.id}/actions/sync`} label="Refresh" /></span> : null}</td></tr>
          ))}
        </Table>
        <p className="type-body-sm mt-3 text-ink-muted">Staff can suspend, reactivate and refresh. Passwords are never visible or settable by staff; the customer chooses them.</p>
      </Section>
      <Section title="Recent operations">
        <Table caption="Operations" head={["When", "Change", "Status"]} empty="No operations.">
          {d.operations.map((o) => <tr key={o.id}><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td><Link href={`/admin/email/operations/${o.id}`} className="text-primary underline">{MAIL_ACTION[o.action] ?? o.action}</Link><span className="type-body-sm block text-ink-muted">{o.subject}</span></td><td><Status value={o.status} />{o.error ? <span className="type-body-sm block text-danger">{o.error}</span> : null}</td></tr>)}
        </Table>
      </Section>
    </>
  );
}
