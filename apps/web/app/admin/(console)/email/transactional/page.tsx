import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { EmailNav } from "@/components/admin/EmailNav";
import { EmailWebhookUrl } from "@/components/admin/EmailParts";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { MAIL_ADAPTER, MAIL_FEATURE, type MailAccount, type SendingDomain } from "@/lib/email/staff";

export const metadata: Metadata = { title: "Transactional email" };
export const dynamic = "force-dynamic";

export default async function Transactional() {
  const me = await requireStaff("services.view");
  const res = await backend<MailAccount[]>("/staff/email/transactional-accounts", { auth: "staff" });
  const manage = me.permissions.includes("providers.manage");
  const domains = res.ok ? await Promise.all(res.data.map(async (a) => [a.id, await backend<SendingDomain[]>(`/staff/email/transactional-accounts/${a.id}/sending-domains`, { auth: "staff" })] as const)) : [];
  const byAccount = new Map(domains);
  return (
    <>
      <PageHeader title="Transactional email" description="How the platform sends its own mail (invoices, password resets, alerts). It never carries customer mailboxes, and it never sends to an address on the suppression list. “Accepted” means the provider took the message, not that it arrived." />
      <EmailNav active="/admin/email/transactional" />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Section title="Sending providers">
            <Table caption="Transactional providers" head={["Provider", "Sender", "Last check", "Status", ""]} empty={res.data.length ? undefined : "No sending provider yet. Add one below. Until then, platform mail uses the application’s own mailer."}>
              {res.data.map((a) => (
                <tr key={a.id} data-testid="tx-account">
                  <td><span className="type-label">{a.label}</span><span className="type-body-sm block text-ink-muted">{MAIL_ADAPTER[a.adapter] ?? a.adapter} · {a.endpoint ?? "default address"}</span><span className="type-body-sm block text-ink-muted">Credentials set: {a.credentials_set.join(", ") || "none"}</span></td>
                  <td>{String(a.settings.from_address ?? "—")}<span className="type-body-sm block text-ink-muted">{a.messages_24h ?? 0} messages in 24 h · priority {String(a.settings.priority ?? 0)}</span><span className="type-body-sm block text-ink-muted">{a.features.map((f) => MAIL_FEATURE[f] ?? f).join(", ")}</span></td>
                  <td>{a.last_check_ok === null ? "Never" : <Badge tone={a.last_check_ok ? "success" : "danger"}>{a.last_check_ok ? "Passed" : "Failed"}</Badge>}{a.last_health_at ? <span className="type-body-sm block text-ink-muted">{formatDateTime(a.last_health_at)}</span> : null}{a.last_health_message && !a.last_check_ok ? <span className="type-body-sm block text-danger">{a.last_health_message}</span> : null}</td>
                  <td><Badge tone={a.status === "active" ? "success" : "neutral"} dot>{a.status}</Badge></td>
                  <td>{manage ? <span className="flex flex-col items-start gap-2"><span className="flex flex-wrap gap-2"><ActionButton area="email" path={`transactional-accounts/${a.id}/verify`} label="Test connection" variant="secondary" />
                    <ActionButton area="email" path={`transactional-accounts/${a.id}`} method="PATCH" body={{ status: a.status === "active" ? "disabled" : "active" }} label={a.status === "active" ? "Disable" : "Enable"} confirm={a.status === "active" ? "Disable this provider? Platform mail will use the next provider, or the application mailer." : undefined} /></span>
                    <EmailWebhookUrl accountId={a.id} configured={Boolean(a.webhook_configured)} /></span> : null}</td>
                </tr>
              ))}
            </Table>
          </Section>
          {manage ? res.data.map((a) => (
            <div key={a.id} className="grid gap-x-6 lg:grid-cols-2">
              <Section title={`Send a test message through ${a.label}`} description="Uses the sender address set on the account. Check that it actually arrives.">
                <EntityForm area="email" path={`transactional-accounts/${a.id}/test-send`} method="POST" submitLabel="Send test" fields={[{ name: "to", label: "Send to", type: "text", required: true, width: "full" }]} />
              </Section>
              <Section title={`Sending domains on ${a.label}`} description="Domains the provider signs for. Publish both records at the domain’s DNS, then verify. The provider confirms; we do not assume.">
                {(() => { const sd = byAccount.get(a.id); return sd?.ok ? (
                  <Table caption="Sending domains" head={["Domain", "DKIM", "Return-Path", ""]} empty="No sending domains.">
                    {sd.data.map((d) => (
                      <tr key={d.id}><td>{d.domain}{d.last_error ? <span className="type-body-sm block text-danger">{d.last_error}</span> : null}</td>
                        <td><Badge tone={d.dkim.verified ? "success" : "warning"}>{d.dkim.verified ? "Verified" : "Pending"}</Badge>{!d.dkim.verified && d.dkim.host ? <span className="type-mono-sm block break-all text-ink-muted">TXT {d.dkim.host}<br />{d.dkim.value}</span> : null}</td>
                        <td><Badge tone={d.return_path.verified ? "success" : "warning"}>{d.return_path.verified ? "Verified" : "Pending"}</Badge>{!d.return_path.verified && d.return_path.host ? <span className="type-mono-sm block break-all text-ink-muted">CNAME {d.return_path.host}<br />{d.return_path.value}</span> : null}</td>
                        <td><ActionButton area="email" path={`transactional-accounts/${a.id}/sending-domains/${d.id}/verify`} label="Verify" variant="secondary" /></td></tr>
                    ))}
                  </Table>
                ) : <p className="text-danger">{sd && !sd.ok ? sd.problem.detail : "Could not load."}</p>; })()}
                <div className="mt-4"><EntityForm area="email" path={`transactional-accounts/${a.id}/sending-domains`} method="POST" submitLabel="Add sending domain" resetOnSave fields={[{ name: "domain", label: "Domain", type: "text", required: true, placeholder: "mail.example.com", width: "full" }]} /></div>
              </Section>
            </div>
          )) : null}
        </>
      )}
      {manage ? (
        <Section title="Add a sending provider" description="Postmark needs a server token for the message stream you want to use. A generic SMTP relay needs a host, a username and a password. Use a dedicated token or user, and test the connection before relying on it.">
          <EntityForm area="email" path="transactional-accounts" method="POST" submitLabel="Add provider" resetOnSave initial={{ adapter: "postmark", requests_per_minute: 300, verify_tls: true }} fields={[
            { name: "label", label: "Label", type: "text", required: true, width: "third" },
            { name: "adapter", label: "Provider", type: "select", required: true, options: [{ value: "postmark", label: "Postmark" }, { value: "smtp", label: "SMTP relay" }], width: "third" },
            { name: "endpoint", label: "Address", type: "text", placeholder: "SMTP relay: smtp.example.com:587", hint: "Leave blank for Postmark. For SMTP: host or host:port.", width: "third" },
            { name: "credentials.server_token", label: "Postmark server token", type: "text", hint: "Postmark only.", width: "third" },
            { name: "credentials.username", label: "SMTP username", type: "text", hint: "SMTP only.", width: "third" },
            { name: "credentials.password", label: "SMTP password", type: "text", hint: "SMTP only.", width: "third" },
            { name: "settings.from_address", label: "Sender address", type: "text", placeholder: "no-reply@example.com", hint: "Must be on a verified sending domain.", width: "third" },
            { name: "settings.from_name", label: "Sender name", type: "text", width: "third" },
            { name: "settings.message_stream", label: "Postmark message stream", type: "text", placeholder: "outbound", width: "third" },
            { name: "settings.priority", label: "Priority", type: "number", hint: "Lower is tried first.", width: "third" },
            { name: "requests_per_minute", label: "Requests per minute", type: "number", width: "third" },
            { name: "verify_tls", label: "Verify the TLS certificate", type: "checkbox", width: "third" },
          ]} />
        </Section>
      ) : null}
    </>
  );
}
