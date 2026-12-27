import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { money } from "@/lib/portal/format";
import type { Pagination } from "@/lib/portal/types";
import { ORDER_STATUS_LABEL, ORDER_STATUS_TONE, type OrderSummary } from "@/lib/api/orders";

export const metadata: Metadata = { title: "Orders" };
export const dynamic = "force-dynamic";

type Overview = { by_status: Record<string, number>; needs_action: Record<string, number>; carts: Record<string, number> };

const QUEUES: [string, string, string][] = [
  ["transfers", "transfers_to_verify", "Bank transfers to verify"],
  ["review", "payments_in_review", "Payments in review"],
  ["provisioning", "manual_provisioning", "Waiting to be set up"],
  ["held", "on_hold", "On hold"],
  ["refunds", "refunds_to_approve", "Refunds to decide"],
];

export default async function OrdersAdminPage({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("orders.view");
  const q = await searchParams;
  const [ov, list] = await Promise.all([
    backend<Overview>("/staff/orders/overview", { auth: "staff" }),
    backend<OrderSummary[]>(`/staff/orders?${new URLSearchParams(Object.entries({ page: q.page, status: q.status, queue: q.queue, q: q.q }).filter((e): e is [string, string] => Boolean(e[1]))).toString()}`, { auth: "staff" }),
  ]);
  const href = (p: Record<string, string>) => `/admin/orders?${new URLSearchParams(p).toString()}`;
  return (
    <>
      <PageHeader title="Orders" description="Every order from checkout to activation. Interventions need a reason and are recorded on the order and in the activity log." />
      {ov.ok ? (
        <div className="mb-6 grid gap-3 sm:grid-cols-3 lg:grid-cols-5">
          {QUEUES.map(([queue, k, label]) => (
            <Link key={queue} href={href({ queue })} className={`rounded-xl border p-4 hover:border-primary ${q.queue === queue ? "border-primary bg-primary-soft/30" : "border-line bg-surface"}`}>
              <p className="type-heading-md tabular-nums text-ink">{ov.data.needs_action[k] ?? 0}</p><p className="type-body-sm text-ink-muted">{label}</p>
            </Link>
          ))}
        </div>
      ) : null}
      {ov.ok ? <p className="type-body-sm mb-4 text-ink-muted">Carts: {ov.data.carts.active} active · {ov.data.carts.idle_24h} idle over a day · {ov.data.carts.abandoned_30d} abandoned and {ov.data.carts.converted_30d} ordered in the last 30 days.</p> : null}

      <form className="mb-4 flex flex-wrap items-end gap-3" action="/admin/orders">
        <label className="type-body-sm flex flex-col gap-1">Search<input name="q" defaultValue={q.q ?? ""} placeholder="Order number, email, reference" className="h-10 w-72 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">Status
          <select name="status" defaultValue={q.status ?? ""} className="h-10 rounded-md border border-line bg-surface px-3">
            <option value="">All</option>{Object.entries(ORDER_STATUS_LABEL).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </select>
        </label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
        {q.q || q.status || q.queue ? <Link href="/admin/orders" className="type-body-sm text-ink-muted hover:text-ink">Clear</Link> : null}
      </form>

      {!list.ok ? <p className="text-danger">{list.problem.detail}</p> : (
        <>
          <Table caption="Orders" head={["Order", "Customer", "Placed", "Total", "Status"]} empty={list.data.length === 0 ? "No orders match." : undefined}>
            {list.data.map((o) => (
              <tr key={o.id} className="border-t border-line">
                <td className="px-4 py-3"><Link href={`/admin/orders/${o.id}`} className="type-label text-primary hover:underline">{o.number}</Link></td>
                <td className="type-body-sm px-4 py-3"><span className="block text-ink">{o.organization}</span><span className="text-ink-muted">{o.contact_email}</span></td>
                <td className="type-body-sm px-4 py-3 text-ink-muted">{formatDateTime(o.placed_at)}</td>
                <td className="type-body-sm px-4 py-3 tabular-nums">{money(o.total_minor, o.currency)}</td>
                <td className="px-4 py-3"><Badge tone={ORDER_STATUS_TONE[o.status] ?? "neutral"} dot>{o.status_label}</Badge>{o.on_hold ? <Badge tone="warning" className="ml-2">Held</Badge> : null}</td>
              </tr>
            ))}
          </Table>
          <Pager base="/admin/orders" current={q} pagination={list.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}
