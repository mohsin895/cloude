import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { AdminSubscriptionRow } from "@/lib/billing/types";
import { CYCLE_LABEL, money } from "@/lib/portal/format";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Subscriptions" };
export const dynamic = "force-dynamic";

export default async function AdminSubscriptions({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("billing.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, q: q.q }).filter((e): e is [string, string] => Boolean(e[1])));
  const res = await backend<AdminSubscriptionRow[]>(`/staff/billing/subscriptions?${query}`, { auth: "staff" });
  return (
    <>
      <PageHeader title="Subscriptions" description="Renewals are invoiced ahead of the period end and paid from customer credit when auto-pay is on. Hourly servers are billed monthly in arrears." />
      <FinanceNav active="/admin/billing/subscriptions" permissions={me.permissions} />
      <form className="mb-4 flex flex-wrap items-end gap-3" action="/admin/billing/subscriptions">
        <label className="type-body-sm flex flex-col gap-1">Search<input name="q" defaultValue={q.q ?? ""} placeholder="Customer or service" className="h-10 w-64 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">Status<select name="status" defaultValue={q.status ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{["active", "past_due", "suspended", "cancelled"].map((s) => <option key={s} value={s}>{s.replace("_", " ")}</option>)}</select></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
      </form>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Subscriptions" head={["Customer", "Service", "Billing", "Price", "Period ends", "Status"]} empty={res.data.length ? undefined : "No subscriptions match."}>
            {res.data.map((s) => (
              <tr key={s.id}>
                <td><Link href={`/admin/billing/subscriptions/${s.id}`} className="type-label text-primary hover:underline">{s.organization}</Link></td>
                <td>{s.service}<span className="type-body-sm block text-ink-muted">{s.plan}</span></td>
                <td>{s.billing_model === "hourly_arrears" ? "Hourly (in arrears)" : CYCLE_LABEL[s.cycle] ?? s.cycle}</td>
                <td className="tabular-nums">{money(s.amount_minor, s.currency)}</td>
                <td className="whitespace-nowrap">{formatDate(s.current_period_end)}{s.renewal_invoiced ? <Badge tone="info" className="ml-2">Invoiced</Badge> : null}</td>
                <td><Status value={s.status} />{!s.auto_renew ? <span className="type-body-sm block text-ink-muted">Auto-renew off</span> : null}</td>
              </tr>
            ))}
          </Table>
          <Pager base="/admin/billing/subscriptions" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}
