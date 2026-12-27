import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Back, KeyValues, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { KIND_LABEL } from "@/lib/billing/types";
import { CYCLE_LABEL, money } from "@/lib/portal/format";

export const metadata: Metadata = { title: "Subscription" };
export const dynamic = "force-dynamic";

type Sub = {
  id: string; organization_id: string; status: string; billing_model: string; cycle: string; currency: string; amount_minor: number; auto_renew: boolean;
  current_period_start: string; current_period_end: string; grace_until: string | null; suspended_at: string | null;
  schedules: { id: string; action: string; status: string; effective_at: string; result: string | null }[];
  events: { type: string; payload: string | null; created_at: string }[];
  usage_this_month: { metric: string; quantity: string }[];
  invoices: { id: string; number: string | null; kind: string; status: string; total: string; period_start: string | null; issued_at: string | null }[];
};

export default async function AdminSubscription({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("billing.view");
  const manage = me.permissions.includes("billing.manage");
  const { id } = await params;
  const res = await backend<Sub>(`/staff/billing/subscriptions/${encodeURIComponent(id)}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const s = res.data;
  return (
    <>
      <Back href="/admin/billing/subscriptions" label="Subscriptions" />
      <PageHeader title="Subscription" description={<span className="inline-flex items-center gap-2"><Status value={s.status} /><Link href={`/admin/billing/wallets/${s.organization_id}`} className="underline">Customer account</Link></span>} />
      <FinanceNav active="/admin/billing/subscriptions" permissions={me.permissions} />
      <div className="grid gap-6 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <Section title="Billing">
            <KeyValues items={[
              ["Price", `${money(s.amount_minor, s.currency)} ${s.billing_model === "hourly_arrears" ? "per hour" : CYCLE_LABEL[s.cycle] ?? s.cycle}`],
              ["Period", `${formatDate(s.current_period_start)} – ${formatDate(s.current_period_end)}`],
              ["Auto-renew", s.auto_renew ? "On" : "Off"], ["Grace until", s.grace_until ? formatDate(s.grace_until) : "—"],
              ["Suspended", s.suspended_at ? formatDateTime(s.suspended_at) : "—"],
              ["Usage this month", s.usage_this_month.map((u) => `${u.metric}: ${u.quantity}`).join(" · ") || "—"],
            ]} />
          </Section>
          <Section title="Invoices">
            <Table caption="Invoices" head={["Invoice", "Type", "Period", "Total", "Status"]} empty={s.invoices.length ? undefined : "None yet."}>
              {s.invoices.map((i) => <tr key={i.id}><td><Link href={`/admin/billing/invoices/${i.id}`} className="type-label text-primary hover:underline">{i.number ?? "Draft"}</Link></td><td>{KIND_LABEL[i.kind] ?? i.kind}</td><td>{formatDate(i.period_start)}</td><td className="tabular-nums">{s.currency} {Number(i.total).toFixed(2)}</td><td><Status value={i.status} /></td></tr>)}
            </Table>
          </Section>
          <Section title="History">
            <ul className="type-body-sm flex flex-col gap-1">{s.events.map((e, k) => <li key={k}><span className="text-ink-muted">{formatDateTime(e.created_at)}</span> · {e.type}</li>)}</ul>
            {s.schedules.length ? <><p className="type-label mt-4 text-ink">Schedules</p><ul className="type-body-sm flex flex-col gap-1">{s.schedules.map((x) => <li key={x.id}>{x.action} · {x.status} · {formatDateTime(x.effective_at)}{x.result ? ` — ${x.result}` : ""}</li>)}</ul></> : null}
          </Section>
        </div>
        {manage ? (
          <div>
            {s.billing_model === "advance" && s.status !== "cancelled" ? <Section title="Renewal" description="Raises the next period’s invoice now, if not already raised."><ActionButton area="billing" path={`subscriptions/${s.id}/renew`} label="Invoice the renewal now" variant="secondary" /></Section> : null}
            <Section title="Grace period" description="Holds off suspension until this date.">
              <EntityForm area="billing" path={`subscriptions/${s.id}/grace`} method="POST" submitLabel="Extend grace" fields={[{ name: "until", label: "Until", type: "date", required: true }, { name: "reason", label: "Reason", type: "textarea", required: true }]} />
            </Section>
            {s.status === "suspended" || s.status === "past_due" ? (
              <Section title="Reinstate" description="Restores the service without payment (queues an unsuspend job for the operations team).">
                <EntityForm area="billing" path={`subscriptions/${s.id}/reinstate`} method="POST" submitLabel="Reinstate" fields={[{ name: "reason", label: "Reason", type: "textarea", required: true }]} />
              </Section>
            ) : null}
          </div>
        ) : null}
      </div>
    </>
  );
}
