import type { Metadata } from "next";
import Link from "next/link";
import { EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Denied, Pager, Status, Table, Toolbar, Unavailable } from "@/components/portal/Bits";
import { formatDate } from "@/lib/auth/format";
import { CYCLE_LABEL, money, TYPE_LABEL } from "@/lib/portal/format";
import { getActiveOrg, params, portal } from "@/lib/portal/org";
import type { Pagination, SubscriptionRow } from "@/lib/portal/types";
import { subscriptionAutoRenewAction } from "../../portal-actions";

export const metadata: Metadata = { title: "Subscriptions" };
const BASE = "/account/billing/subscriptions";

export default async function SubscriptionsPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view")) return <><PageHeader title="Subscriptions" /><Denied what="subscriptions" /></>;
  const current = params(await searchParams, ["status", "search", "page"]);
  const res = await portal<SubscriptionRow[]>(active.org.id, "billing/subscriptions", { query: { ...current, per_page: 25 } });
  if (!res.ok) return <><PageHeader title="Subscriptions" /><Unavailable detail={res.problem.detail} /></>;
  const canManage = Boolean(res.meta.can_manage);
  return (
    <>
      <PageHeader title="Subscriptions" description="Recurring charges for your services. Turning off auto-renew lets a service end at the close of its paid period." />
      <Toolbar base={BASE} current={current} search="Search services" filters={[{ name: "status", label: "Status", options: ["active", "past_due", "suspended", "cancelled"].map((v) => ({ value: v, label: v.replace("_", " ").replace(/^./, (c) => c.toUpperCase()) })) }]} />
      <Table caption="Subscriptions" head={["Service", "Status", "Price", "Next due", "Auto-renew"]} empty={<EmptyState icon={<Icon name="activity" />} title="No subscriptions" />}>
        {res.data.map((s) => (
          <tr key={s.id}>
            <td><Link href={`/account/billing/subscriptions/${s.id}`} className="type-label text-ink hover:underline">{s.name}</Link><span className="type-body-sm block text-ink-muted">{TYPE_LABEL[s.type] ?? s.type} · {s.plan}</span></td>
            <td><Status value={s.status} />{s.cancel_at ? <span className="type-body-sm block text-ink-muted">Ends {formatDate(s.cancel_at)}</span> : null}</td>
            <td className="whitespace-nowrap tabular-nums">{money(s.amount_minor, s.currency)}<span className="block text-ink-muted">{CYCLE_LABEL[s.cycle] ?? s.cycle}</span></td>
            <td className="whitespace-nowrap">{formatDate(s.next_due_at)}</td>
            <td>
              {canManage && !s.cancel_at && s.status !== "cancelled" ? (
                <form action={subscriptionAutoRenewAction} className="flex items-center gap-2">
                  <input type="hidden" name="subscription" value={s.id} /><input type="hidden" name="auto_renew" value={s.auto_renew ? "0" : "1"} />
                  <span className="type-body-sm">{s.auto_renew ? "On" : "Off"}</span>
                  <button type="submit" className="type-label rounded-sm px-2 py-1 text-primary hover:bg-surface-sunken" aria-label={`${s.auto_renew ? "Turn off" : "Turn on"} auto-renew for ${s.name}`}>{s.auto_renew ? "Turn off" : "Turn on"}</button>
                </form>
              ) : (s.auto_renew ? "On" : "Off")}
            </td>
          </tr>
        ))}
      </Table>
      <Pager base={BASE} current={current} pagination={res.meta.pagination as Pagination | undefined} />
    </>
  );
}
