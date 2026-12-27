import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { PlanChangeConfirm, PlanPicker, WithdrawSchedule } from "@/components/billing/PortalBilling";
import { Back, Denied, KeyValues, Status, Table, Unavailable } from "@/components/portal/Bits";
import { formatDate } from "@/lib/auth/format";
import { KIND_LABEL, type ChangePreview, type PortalSubscription } from "@/lib/billing/types";
import { CYCLE_LABEL, money } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";

export const metadata: Metadata = { title: "Subscription" };
export const dynamic = "force-dynamic";

const METRIC: Record<string, string> = { instance_hours: "Server hours" };

export default async function SubscriptionPage({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<Record<string, string>> }) {
  const { id } = await params;
  const q = await searchParams;
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("billing.view")) return <Denied what="subscriptions" />;
  const res = await portal<PortalSubscription>(active.org.id, `billing/subscriptions/${id}`);
  if (!res.ok) { if (res.status === 404) notFound(); return <Unavailable detail={res.problem.detail} />; }
  const s = res.data;
  const m = (v: number) => money(v, s.currency);
  const plan = /^[0-9a-z]{26}$/.test(q.plan ?? "") ? q.plan! : null;
  const preview = plan ? await portal<ChangePreview>(active.org.id, `billing/subscriptions/${id}/change-preview`, { method: "POST", body: { plan_id: plan } }) : null;
  const pending = s.schedules.some((x) => x.action === "change_plan");
  const hourly = s.billing_model === "hourly_arrears";

  return (
    <>
      <Back href="/account/billing/subscriptions" label="Subscriptions" />
      <PageHeader title={`${s.service.product} — ${s.service.plan}`} description={<span className="inline-flex items-center gap-2"><Status value={s.status} />{s.service.label}</span>} />
      {q.changed === "now" ? <Notice tone="success" className="mb-6">Your plan has changed. Any credit has been added to your balance.</Notice> : null}
      {q.changed === "scheduled" ? <Notice tone="success" className="mb-6">The change is scheduled for the end of this period.</Notice> : null}
      {s.status === "suspended" ? <Notice tone="danger" className="mb-6">This service is suspended for an unpaid invoice. Paying it restores the service.</Notice> : null}
      {s.status === "past_due" ? <Notice tone="warning" className="mb-6">A renewal invoice is overdue. Pay it to avoid suspension.</Notice> : null}

      <div className="grid gap-6 lg:grid-cols-2">
        <Section title="Billing">
          <KeyValues items={[
            ["Price", hourly ? `${m(s.amount_minor)} per hour, billed monthly for the hours used` : `${m(s.amount_minor)} ${CYCLE_LABEL[s.cycle] ?? s.cycle}`],
            [hourly ? "This month started" : "Current period", hourly ? formatDate(s.current_period_start) : `${formatDate(s.current_period_start)} – ${formatDate(s.current_period_end)}`],
            ["Renews", s.cancel_at ? `Ends ${formatDate(s.cancel_at)}` : s.auto_renew ? (hourly ? "Every month" : formatDate(s.current_period_end)) : "Auto-renew is off"],
            ["Service", <Link key="svc" href={`/account/service/${s.service.id}`} className="text-primary underline">Manage the service</Link>],
          ]} />
        </Section>
        <Section title="Usage this month" description={hourly ? "Billed after the month closes. Figures update hourly." : "Metered extras, if your plan has any."}>
          {s.usage_this_month.length ? (
            <ul className="type-body-md divide-y divide-line">{s.usage_this_month.map((u) => <li key={u.metric} className="flex justify-between py-2"><span>{METRIC[u.metric] ?? u.metric.replace(/_/g, " ")}</span><span className="tabular-nums">{Number(u.quantity).toLocaleString("en")}</span></li>)}</ul>
          ) : <p className="type-body-sm text-ink-muted">No usage recorded yet this month.</p>}
        </Section>
      </div>

      {s.schedules.length ? (
        <Section title="Scheduled changes">
          <ul className="flex flex-col gap-2">{s.schedules.map((x) => (
            <li key={x.id} className="type-body-md flex flex-wrap items-center justify-between gap-2 rounded-lg border border-line p-3">
              <span>{x.action === "change_plan" ? `Change to ${x.plan ?? "a new plan"}` : x.action === "cancel" ? "Cancellation" : x.action} · {x.invoice_id ? <Link href={`/account/billing/invoices/${x.invoice_id}`} className="underline">waiting for payment</Link> : `from ${formatDate(x.effective_at)}`}</span>
              {s.can_manage ? <WithdrawSchedule subscription={s.id} schedule={x.id} /> : null}
            </li>
          ))}</ul>
        </Section>
      ) : null}

      {s.can_manage && !hourly && s.plans.length > 1 && s.status === "active" && !s.cancel_at ? (
        <Section title="Change plan" description="Upgrades are charged for the rest of the period and apply once paid. Downgrades apply at the end of the period, or now with a credit to your balance.">
          {pending ? <p className="type-body-sm text-ink-muted">A plan change is already pending. Withdraw it first to choose another.</p> : (
            <div className="flex flex-col gap-4">
              <PlanPicker plans={s.plans} currency={s.currency} base={`/account/billing/subscriptions/${s.id}`} />
              {preview && !preview.ok ? <Notice tone="danger">{preview.problem.detail}</Notice> : null}
              {preview?.ok && preview.data.direction !== "same" ? <PlanChangeConfirm subscription={s.id} preview={preview.data} canSchedule /> : null}
            </div>
          )}
        </Section>
      ) : null}

      <Section title="Invoices">
        <Table caption="Invoices for this subscription" head={["Invoice", "Type", "Issued", "Total", "Status"]} empty={s.invoices.length ? undefined : "No invoices yet."}>
          {s.invoices.map((i) => (
            <tr key={i.id}><td><Link href={`/account/billing/invoices/${i.id}`} className="type-label text-primary hover:underline">{i.number}</Link></td><td>{KIND_LABEL[i.kind] ?? i.kind}</td><td>{formatDate(i.issued_at)}</td><td className="tabular-nums">{m(i.total_minor)}</td><td><Status value={i.status} /></td></tr>
          ))}
        </Table>
      </Section>
    </>
  );
}
