import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { PaymentNav } from "@/components/admin/PaymentNav";
import { Pager, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/portal/types";
import type { StaffPaymentEvent } from "@/lib/payments/staff";

export const metadata: Metadata = { title: "Provider notifications" };
export const dynamic = "force-dynamic";

export default async function PaymentEventsPage({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("payments.view");
  const q = await searchParams;
  const qs = new URLSearchParams(Object.entries({ page: q.page, gateway: q.gateway, problems: q.problems }).filter((e): e is [string, string] => Boolean(e[1]))).toString();
  const list = await backend<StaffPaymentEvent[]>(`/staff/payments/events?${qs}`, { auth: "staff" });
  return (
    <>
      <PageHeader title="Provider notifications" description="Every notification payment providers have sent. Each one is stored once: a repeat is acknowledged and ignored. A notification never confirms a payment by itself; the provider is asked about the payment each time." />
      <PaymentNav active="/admin/payments/events" />
      <p className="type-body-sm mb-4 flex gap-3">
        <Link href="/admin/payments/events" className={q.problems ? "text-primary hover:underline" : "text-ink"}>All</Link>
        <Link href="/admin/payments/events?problems=1" className={q.problems ? "text-ink" : "text-primary hover:underline"}>Rejected or failed</Link>
      </p>
      {!list.ok ? <p className="text-danger">{list.problem.detail}</p> : (
        <>
          <Table caption="Provider notifications" head={["Received", "Provider", "Event", "Payment", "Signature", "Result"]} empty={list.data.length === 0 ? "Nothing received yet." : undefined}>
            {list.data.map((e) => (
              <tr key={e.id} className="border-t border-line" data-testid="event-row">
                <td className="type-body-sm whitespace-nowrap px-4 py-3 text-ink-muted">{formatDateTime(e.received_at)}</td>
                <td className="type-body-sm px-4 py-3">{e.gateway}</td>
                <td className="px-4 py-3"><span className="type-body-sm block text-ink">{e.type ?? "—"}</span><span className="type-mono-sm text-ink-muted">{e.event_id}</span></td>
                <td className="type-body-sm px-4 py-3">{e.payment_id ? <Link href={`/admin/payments/${e.payment_id}`} className="type-mono-sm text-primary hover:underline">{e.reference ?? "Open"}</Link> : "—"}</td>
                <td className="px-4 py-3">{e.signature_valid ? <Badge tone="success">Accepted</Badge> : <Badge tone="danger">Rejected</Badge>}</td>
                <td className="type-body-sm px-4 py-3">{e.error ? <span className="text-danger">{e.error}</span> : e.processed_at ? "Processed" : "Not processed"}</td>
              </tr>
            ))}
          </Table>
          <Pager base="/admin/payments/events" current={q} pagination={list.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}
