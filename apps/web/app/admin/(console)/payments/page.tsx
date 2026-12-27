import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { PAYMENT_TONE, PaymentNav } from "@/components/admin/PaymentNav";
import { Pager, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/portal/types";
import type { StaffPaymentRow } from "@/lib/payments/staff";

export const metadata: Metadata = { title: "Payments" };
export const dynamic = "force-dynamic";

const STATUSES = ["initiated", "pending", "succeeded", "failed", "cancelled", "refunded", "partially_refunded", "disputed"];
const label = (s: string) => s.replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase());

export default async function PaymentsAdminPage({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("payments.view");
  const q = await searchParams;
  const qs = new URLSearchParams(Object.entries({ page: q.page, status: q.status, gateway: q.gateway, review: q.review, livemode: q.livemode, search: q.search, from: q.from, to: q.to }).filter((e): e is [string, string] => Boolean(e[1]))).toString();
  const list = await backend<StaffPaymentRow[]>(`/staff/payments?${qs}`, { auth: "staff" });
  const summary = list.ok ? (list.meta.summary as { needs_review: number; open: number; failed_7d: number } | undefined) : undefined;
  return (
    <>
      <PageHeader title="Payments" description="Every payment, with what the provider last reported. A payment counts only after the provider confirmed it; anything that does not match is held here for review." />
      <PaymentNav active="/admin/payments" />
      {summary ? (
        <div className="mb-6 grid gap-3 sm:grid-cols-3">
          <Link href="/admin/payments?review=1" className={`rounded-xl border p-4 hover:border-primary ${q.review === "1" ? "border-primary bg-primary-soft/30" : "border-line bg-surface"}`}><p className="type-heading-md tabular-nums text-ink">{summary.needs_review}</p><p className="type-body-sm text-ink-muted">Held for review</p></Link>
          <Link href="/admin/payments?status=pending" className="rounded-xl border border-line bg-surface p-4 hover:border-primary"><p className="type-heading-md tabular-nums text-ink">{summary.open}</p><p className="type-body-sm text-ink-muted">Open, waiting for the customer or provider</p></Link>
          <Link href="/admin/payments?status=failed" className="rounded-xl border border-line bg-surface p-4 hover:border-primary"><p className="type-heading-md tabular-nums text-ink">{summary.failed_7d}</p><p className="type-body-sm text-ink-muted">Failed in the last 7 days</p></Link>
        </div>
      ) : null}
      <form className="mb-4 flex flex-wrap items-end gap-3" action="/admin/payments">
        <label className="type-body-sm flex flex-col gap-1">Search<input name="search" defaultValue={q.search ?? ""} placeholder="Reference, provider id, customer, order" className="h-10 w-72 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">Status
          <select name="status" defaultValue={q.status ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{STATUSES.map((s) => <option key={s} value={s}>{label(s)}</option>)}</select>
        </label>
        <label className="type-body-sm flex flex-col gap-1">Provider
          <select name="gateway" defaultValue={q.gateway ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{["sslcommerz", "aamarpay", "shurjopay", "stripe", "paypal", "bank-transfer", "wallet"].map((s) => <option key={s} value={s}>{s}</option>)}</select>
        </label>
        <label className="type-body-sm flex flex-col gap-1">Mode
          <select name="livemode" defaultValue={q.livemode ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option><option value="1">Live</option><option value="0">Sandbox</option></select>
        </label>
        <label className="type-body-sm flex flex-col gap-1">From<input type="date" name="from" defaultValue={q.from ?? ""} className="h-10 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">To<input type="date" name="to" defaultValue={q.to ?? ""} className="h-10 rounded-md border border-line bg-surface px-3" /></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
        {Object.values(q).some(Boolean) ? <Link href="/admin/payments" className="type-body-sm text-ink-muted hover:text-ink">Clear</Link> : null}
      </form>
      {!list.ok ? <p className="text-danger">{list.problem.detail}</p> : (
        <>
          <Table caption="Payments" head={["Reference", "Customer", "Provider", "Created", "Amount", "Status"]} empty={list.data.length === 0 ? "No payments match." : undefined}>
            {list.data.map((p) => (
              <tr key={p.id} className="border-t border-line" data-testid="payment-row">
                <td className="px-4 py-3"><Link href={`/admin/payments/${p.id}`} className="type-mono-sm text-primary hover:underline">{p.reference}</Link><span className="type-body-sm block text-ink-muted">{p.order_number ?? p.invoice_number ?? "—"}</span></td>
                <td className="type-body-sm px-4 py-3">{p.organization}</td>
                <td className="type-body-sm px-4 py-3">{p.gateway_name}{p.livemode ? <Badge tone="danger" className="ml-2">Live</Badge> : null}</td>
                <td className="type-body-sm px-4 py-3 text-ink-muted">{formatDateTime(p.created_at)}</td>
                <td className="type-body-sm whitespace-nowrap px-4 py-3 tabular-nums">{p.currency} {p.amount}</td>
                <td className="px-4 py-3"><Badge tone={PAYMENT_TONE[p.status] ?? "neutral"} dot>{label(p.status)}</Badge>{p.needs_review ? <Badge tone="warning" className="ml-2">Review</Badge> : null}</td>
              </tr>
            ))}
          </Table>
          <Pager base="/admin/payments" current={q} pagination={list.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}
