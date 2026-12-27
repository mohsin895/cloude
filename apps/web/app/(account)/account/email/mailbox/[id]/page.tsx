import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Back, Denied, KeyValues, Status, Table, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import { megabytes } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { DomainDetail, MailboxDetail } from "@/lib/email/types";
import { ClientBlock } from "../../ClientBlock";
import { DeleteMailboxForm, MigrationForm, PasswordForm, QuotaForm, RemoveMigrationForm, SuspendForm } from "../../EmailForms";

export const metadata: Metadata = { title: "Mailbox" };
export const dynamic = "force-dynamic";

export default async function MailboxPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("services.view")) return <Denied what="email" />;
  const res = await portal<MailboxDetail>(active.org.id, `email/mailboxes/${id}`);
  if (!res.ok) { if (res.status === 404) notFound(); return <Unavailable detail={res.problem.detail} />; }
  const b = res.data;
  const can = Boolean((res.meta as { can_manage?: boolean } | undefined)?.can_manage);
  const dom = await portal<DomainDetail>(active.org.id, `email/domains/${b.domain.id}`);
  const max = dom.ok ? dom.data.entitlements.package?.max_quota_mb ?? b.quota_mb : b.quota_mb;
  const live = b.status === "active";
  const suspended = b.status === "suspended";
  const busy = b.pending.length > 0;
  return (
    <>
      <Back href={`/account/email/${b.domain.id}`} label={b.domain.domain} />
      <PageHeader title={b.address} description={<span className="inline-flex items-center gap-2"><Status value={b.status} />{busy ? <span>change in progress</span> : null}</span>} />
      {b.error ? <Notice tone="warning" className="mb-6">The mail platform reported: {b.error}</Notice> : null}
      {b.must_change_password ? <Notice tone="info" className="mb-6">This user will be asked to choose a new password at the next sign-in.</Notice> : null}
      <div className="grid gap-x-6 lg:grid-cols-2">
        <Section title="Storage">
          <KeyValues items={[["Allocated", megabytes(b.quota_mb)], ["Used", b.used_mb !== null ? `${megabytes(b.used_mb)}${b.used_percent !== null ? ` (${b.used_percent}%)` : ""}` : "Not reported yet"], ["Messages", b.messages ?? "—"], ["Usage checked", b.usage_synced_at ? formatDateTime(b.usage_synced_at) : "Not yet"]]} />
          {b.used_percent !== null && b.used_percent >= 85 ? <Notice tone="warning" className="mt-3">This mailbox is {b.used_percent}% full. Mail is refused when it reaches 100%.</Notice> : null}
          {can && (live || suspended) ? <div className="mt-4"><QuotaForm mailboxId={b.id} quota={b.quota_mb} max={max} used={b.used_mb} /></div> : null}
        </Section>
        <Section title="Password">
          <p className="type-body-sm mb-3 text-ink-muted">{b.password_changed_at ? `Last changed ${formatDateTime(b.password_changed_at)}.` : "Set when the mailbox was created."}</p>
          {can && (live || suspended) ? <PasswordForm mailboxId={b.id} /> : <p className="type-body-md text-ink-muted">Only available while the mailbox exists and your role can change it.</p>}
        </Section>
        {can && (live || suspended) ? <Section title="Suspend"><SuspendForm mailboxId={b.id} suspended={suspended} /></Section> : null}
        {can && (live || suspended) ? <Section title="Move mail from another provider"><MigrationForm mailboxId={b.id} /></Section> : null}
      </div>
      {b.migrations.length ? (
        <Section title="Migrations" description="Sync jobs copying mail into this mailbox.">
          <Table caption="Migrations" head={["From", "Every", "Status", ""]}>
            {b.migrations.map((m) => (
              <tr key={m.id}><td className="type-mono-sm break-all">{m.source_user} @ {m.source_host}:{m.source_port}</td><td>{m.interval_minutes} min</td>
                <td><Status value={m.status} />{m.last_message ? <span className="type-body-sm block text-ink-muted">{m.last_message}</span> : null}{m.last_run_at ? <span className="type-body-sm block text-ink-muted">Last run {formatDateTime(m.last_run_at)}</span> : null}</td>
                <td>{can ? <RemoveMigrationForm mailboxId={b.id} migrationId={m.id} /> : null}</td></tr>
            ))}
          </Table>
        </Section>
      ) : null}
      {b.client ? <ClientBlock c={b.client} title="Settings for this mailbox" /> : null}
      <Section title="Recent changes">
        <Table caption="Mailbox changes" head={["When", "Change", "Status"]} empty="No changes yet.">
          {b.operations.filter((o) => !o.action.endsWith("_sync")).map((o) => <tr key={o.id}><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td>{o.label}</td><td><Status value={o.status} />{o.message ? <span className="type-body-sm block text-ink-muted">{o.message}</span> : null}</td></tr>)}
        </Table>
      </Section>
      {can && b.status !== "deleting" ? <Section title="Delete this mailbox"><DeleteMailboxForm mailboxId={b.id} domainId={b.domain.id} address={b.address} /></Section> : null}
    </>
  );
}
