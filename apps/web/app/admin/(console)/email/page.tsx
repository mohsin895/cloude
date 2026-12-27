import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { EmailNav } from "@/components/admin/EmailNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { MAIL_ADAPTER, MAIL_FEATURE, type EmailOverview, type MailAccount } from "@/lib/email/staff";

export const metadata: Metadata = { title: "Business email" };
export const dynamic = "force-dynamic";

const sum = (o?: Record<string, number>) => Object.values(o ?? {}).reduce((a, b) => a + b, 0);

export default async function EmailPlatforms() {
  const me = await requireStaff("services.view");
  const [res, ov] = await Promise.all([backend<MailAccount[]>("/staff/email/mailbox-accounts", { auth: "staff" }), backend<EmailOverview>("/staff/email/overview", { auth: "staff" })]);
  const manage = me.permissions.includes("providers.manage");
  const act = me.permissions.includes("domains.manage");
  const o = ov.ok ? ov.data : null;
  const attention = (o?.operations.needs_review ?? 0) + (o?.operations.failed ?? 0);
  return (
    <>
      <PageHeader title="Business email" description="Customer mailbox hosting is separate from transactional email. These are the mailbox platforms customers’ mailboxes live on. Credentials are encrypted and never shown again." />
      <EmailNav active="/admin/email" />
      {o ? (
        <p className="type-body-md mb-6 flex flex-wrap gap-x-6 gap-y-1 text-ink-muted" data-testid="email-overview">
          <span><strong className="text-ink">{sum(o.domains)}</strong> domains</span>
          <span><strong className="text-ink">{sum(o.mailboxes)}</strong> mailboxes</span>
          <Link href="/admin/email/operations?status=needs_review" className={attention ? "text-warning underline" : ""}><strong>{attention}</strong> operations need attention</Link>
          <span><strong className="text-ink">{o.mailbox_accounts.healthy}</strong> of {o.mailbox_accounts.total} platforms passing their check</span>
          {o.queue.map((q) => <span key={q.label}>{q.label}: queue {q.queue_size}, deferred {q.deferred}, held {q.quarantined}</span>)}
          {act ? <ActionButton area="email" path="sync" label="Sync now" variant="secondary" /> : null}
        </p>
      ) : null}
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Section title="Mailbox platforms">
          <Table caption="Mailbox platforms" head={["Platform", "Type", "Coverage", "Last check", "Status", ""]} empty={res.data.length ? undefined : "No mailbox platform yet. Add one below."}>
            {res.data.map((a) => (
              <tr key={a.id} data-testid="mail-account">
                <td><span className="type-label">{a.label}</span><span className="type-body-sm block text-ink-muted">{a.endpoint ?? "—"} · {a.requests_per_minute}/min</span></td>
                <td>{MAIL_ADAPTER[a.adapter] ?? a.adapter}<span className="type-body-sm block text-ink-muted">Credentials set: {a.credentials_set.join(", ") || "none"}</span></td>
                <td className="tabular-nums">{a.domains ?? 0} domains · {a.services ?? 0} services<span className="type-body-sm block text-ink-muted">{a.features.map((f) => MAIL_FEATURE[f] ?? f).join(", ")}</span></td>
                <td>{a.last_check_ok === null ? "Never" : <Badge tone={a.last_check_ok ? "success" : "danger"}>{a.last_check_ok ? "Passed" : "Failed"}</Badge>}
                  {a.last_health_at ? <span className="type-body-sm block text-ink-muted">{formatDateTime(a.last_health_at)}</span> : null}{a.last_health_message && !a.last_check_ok ? <span className="type-body-sm block text-danger">{a.last_health_message}</span> : null}</td>
                <td><Badge tone={a.status === "active" ? "success" : "neutral"} dot>{a.status}</Badge></td>
                <td>{manage ? <span className="flex flex-wrap gap-2"><ActionButton area="email" path={`mailbox-accounts/${a.id}/verify`} label="Test connection" variant="secondary" />
                  <ActionButton area="email" path={`mailbox-accounts/${a.id}`} method="PATCH" body={{ status: a.status === "active" ? "disabled" : "active" }} label={a.status === "active" ? "Disable" : "Enable"} confirm={a.status === "active" ? "Disable this platform? New mailboxes will not be created on it." : undefined} /></span> : null}</td>
              </tr>
            ))}
          </Table>
        </Section>
      )}
      {manage ? (
        <Section title="Add a mailbox platform" description="Mailcow needs an API key with read-write access (the key’s allowed IPs should include this server). Set the customer-facing host names below, test the connection, then attach it to a service. Nothing here has been run against a live Mailcow until you test it.">
          <EntityForm area="email" path="mailbox-accounts" method="POST" submitLabel="Add platform" resetOnSave initial={{ adapter: "mailcow", requests_per_minute: 120, verify_tls: true }} fields={[
            { name: "label", label: "Label", type: "text", required: true, width: "third" },
            { name: "adapter", label: "Platform", type: "select", required: true, options: [{ value: "mailcow", label: "Mailcow" }], width: "third" },
            { name: "endpoint", label: "API address", type: "text", required: true, placeholder: "mail.example.com", hint: "Host only. HTTPS is always used.", width: "third" },
            { name: "credentials.api_key", label: "API key", type: "text", required: true, width: "third" },
            { name: "requests_per_minute", label: "Requests per minute", type: "number", width: "third" },
            { name: "verify_tls", label: "Verify the TLS certificate", type: "checkbox", width: "third" },
            { name: "settings.mail_host", label: "Mail host shown to customers", type: "text", placeholder: "mail.example.com", hint: "Used for IMAP, POP3 and SMTP settings.", width: "third" },
            { name: "settings.spf_include", label: "SPF include", type: "text", placeholder: "spf.example.com", hint: "Added to customers’ SPF records.", width: "third" },
            { name: "settings.webmail_url", label: "Webmail address", type: "text", placeholder: "https://mail.example.com/SOGo", width: "third" },
            { name: "settings.mx_hosts", label: "MX records", type: "rows", addLabel: "Add MX host", fields: [{ name: "host", label: "Host", type: "text", required: true, width: "half" }, { name: "priority", label: "Priority", type: "number", required: true, width: "half" }] },
          ]} />
        </Section>
      ) : null}
    </>
  );
}
