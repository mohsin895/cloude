import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm } from "@/components/admin/EntityForm";
import { Pager, Status, Table, Toolbar, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Notifications" };
export const dynamic = "force-dynamic";

type Channel = { channel: string; ready: boolean; reason: string | null; driver: string };
type Delivery = { id: string; topic: string; channel: string; status: string; reason: string | null; title: string | null; recipient_type: string; provider: string | null; error: string | null; attempts: number; sent_at: string | null; created_at: string };
type Template = { topic: string; group: string; default_title: string; default_body: string; channels: string[]; overrides: { channel: string; subject: string | null; body: string; active: boolean; provider_template: string | null; approval_status: string | null }[] };
const DB_CHANNEL: Record<string, string> = { email: "mail", in_app: "database", sms: "sms", push: "push", whatsapp: "whatsapp" };
const REASON: Record<string, string> = { sms_not_configured: "No SMS provider credentials are set.", push_not_configured: "No push (FCM) credentials are set.", whatsapp_not_configured: "No WhatsApp Cloud API credentials are set." };

export default async function NotificationsAdmin({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("notifications.manage");
  const q = await searchParams;
  const dq = new URLSearchParams(Object.entries({ page: q.page, status: q.status, channel: q.channel, topic: q.topic }).filter((e): e is [string, string] => Boolean(e[1])));
  const [ch, dl, tp] = await Promise.all([backend<Channel[]>("/staff/notifications/channels", { auth: "staff" }), backend<Delivery[]>(`/staff/notifications/deliveries?${dq}`, { auth: "staff" }), backend<Template[]>("/staff/notifications/templates", { auth: "staff" })]);
  if (!ch.ok) return <Unavailable detail={ch.problem.detail} />;
  const sum = (dl.ok ? dl.meta.summary : {}) as Record<string, number>;
  return (
    <>
      <PageHeader title="Notifications" description="Every message the platform sends is recorded here per channel. A channel with no credentials is shown as not configured and its messages are recorded as skipped: nothing is reported as sent unless the provider accepted it." />
      <Section title="Channels">
        <ul className="grid gap-3 md:grid-cols-5" data-testid="channels">{ch.data.map((c) => (
          <li key={c.channel} className="rounded-xl border border-line bg-surface p-4"><p className="type-label text-ink">{c.channel.replace("_", "-")}</p><p className={`type-body-sm ${c.ready ? "text-success" : "text-warning"}`}>{c.ready ? "Ready" : "Not configured"}</p><p className="type-body-sm text-ink-muted">{c.ready ? `Driver: ${c.driver}` : REASON[c.reason ?? ""] ?? c.reason}</p></li>
        ))}</ul>
      </Section>
      <Section title="Delivery log" description={`Last 24 hours: ${Object.entries(sum).map(([k, v]) => `${v} ${k}`).join(", ") || "nothing recorded"}.`}>
        <Toolbar base="/admin/notifications" current={q} search={undefined} filters={[
          { name: "status", label: "Status", options: ["queued", "sent", "failed", "skipped"].map((v) => ({ value: v, label: v })) },
          { name: "channel", label: "Channel", options: ["email", "in_app", "sms", "push", "whatsapp"].map((v) => ({ value: v, label: v })) },
        ]} />
        {dl.ok ? (
          <>
            <Table caption="Deliveries" head={["When", "Topic", "Channel", "Status", "Detail"]} empty={dl.data.length ? undefined : "No deliveries match."}>
              {dl.data.map((d) => <tr key={d.id}><td className="whitespace-nowrap">{formatDateTime(d.created_at)}</td><td className="type-mono-sm">{d.topic}<span className="type-body-sm block text-ink-muted">{d.title}</span></td><td>{d.channel}{d.provider ? <span className="type-body-sm block text-ink-muted">{d.provider}</span> : null}</td><td><Status value={d.status} /></td><td className="type-body-sm text-ink-muted">{d.reason ?? d.error ?? (d.sent_at ? `Accepted ${formatDateTime(d.sent_at)}` : "")}</td></tr>)}
            </Table>
            <Pager base="/admin/notifications" current={q} pagination={dl.meta.pagination as Pagination | undefined} />
          </>
        ) : <p className="text-danger">{dl.problem.detail}</p>}
      </Section>
      <Section title="Message templates" description="Wording per topic and channel. WhatsApp can only send an approved template: enter the template name exactly as approved by Meta and set its status; anything else is not sent.">
        {tp.ok ? (
          <div className="flex flex-col gap-3">{tp.data.map((t) => (
            <details key={t.topic} className="rounded-lg border border-line bg-surface">
              <summary className="type-label cursor-pointer px-4 py-3 text-ink"><span className="type-mono-sm">{t.topic}</span><span className="type-body-sm ml-2 font-normal text-ink-muted">{t.group} · {t.channels.join(", ")}{t.overrides.length ? ` · ${t.overrides.length} customised` : ""}</span></summary>
              <div className="flex flex-col gap-6 border-t border-line p-4">
                <p className="type-body-sm text-ink-muted">Default: “{t.default_title}” {t.default_body}</p>
                {t.channels.filter((c) => c !== "in_app").map((c) => {
                  const o = t.overrides.find((x) => x.channel === DB_CHANNEL[c]);
                  return <div key={c}><h4 className="type-label mb-2 text-ink">{c}</h4>
                    <EntityForm area="notifications" path={`templates/${t.topic}/${c}`} method="PUT" submitLabel="Save template" initial={{ subject: o?.subject ?? "", body: o?.body ?? "", active: o?.active ?? true, provider_template: o?.provider_template ?? "", approval_status: o?.approval_status ?? "none" }} fields={[
                      ...(c === "email" ? [{ name: "subject", label: "Subject", type: "text" as const, width: "full" as const }] : []),
                      { name: "body", label: "Body", type: "textarea", required: true, hint: "Placeholders look like {number} and {subject}." }, { name: "active", label: "Use this wording", type: "checkbox", width: "third" },
                      ...(c === "whatsapp" ? [{ name: "provider_template", label: "Approved template name", type: "text" as const, width: "third" as const }, { name: "approval_status", label: "Approval", type: "select" as const, required: true, options: [{ value: "none", label: "Not submitted" }, ...["pending", "approved", "rejected"].map((v) => ({ value: v, label: v }))], width: "third" as const }] : []),
                    ]} /></div>;
                })}
              </div>
            </details>
          ))}</div>
        ) : <p className="text-danger">{tp.problem.detail}</p>}
      </Section>
      <p className="type-body-sm text-ink-muted"><Link href="/admin/activity" className="text-primary hover:underline">Settings changes are in the activity log.</Link></p>
    </>
  );
}
