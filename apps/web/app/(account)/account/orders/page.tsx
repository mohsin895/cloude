import type { Metadata } from "next";
import Link from "next/link";
import { Badge, EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Denied, Pager, Table, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import { money } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import { ORDER_STATUS_TONE, type OrderSummary } from "@/lib/api/orders";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Orders" };

export default async function OrdersPage({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view") && !active.can("services.view")) return <><PageHeader title="Orders" /><Denied what="orders" /></>;
  const q = await searchParams;
  const res = await portal<OrderSummary[]>(active.org.id, "orders", { query: { page: q.page, status: q.status } });
  if (!res.ok) return <><PageHeader title="Orders" /><Unavailable detail={res.problem.detail} /></>;
  return (
    <>
      <PageHeader title="Orders" description="Everything you have ordered, from payment to set-up." action={<Link href="/pricing" className="type-label inline-flex h-10 items-center rounded-md bg-primary px-4 text-primary-ink hover:opacity-90">New order</Link>} />
      {res.data.length === 0 ? <EmptyState icon={<Icon name="order" />} title="No orders yet" description="Orders you place appear here with their payment and set-up status." /> : (
        <>
          <Table caption="Orders" head={["Order", "Placed", "Items", "Total", "Status"]}>
            {res.data.map((o) => (
              <tr key={o.id} className="border-t border-line">
                <td className="px-4 py-3"><Link href={`/account/orders/${o.id}`} className="type-label text-primary hover:underline">{o.number}</Link></td>
                <td className="type-body-sm px-4 py-3 text-ink-muted">{formatDateTime(o.placed_at)}</td>
                <td className="type-body-sm px-4 py-3">{o.item_count}</td>
                <td className="type-body-sm px-4 py-3 tabular-nums">{money(o.total_minor, o.currency)}</td>
                <td className="px-4 py-3"><Badge tone={ORDER_STATUS_TONE[o.status] ?? "neutral"} dot>{o.status_label}</Badge>{o.on_hold ? <Badge tone="warning" className="ml-2">Under review</Badge> : null}</td>
              </tr>
            ))}
          </Table>
          <Pager base="/account/orders" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}
