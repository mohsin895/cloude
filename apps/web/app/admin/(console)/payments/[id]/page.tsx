import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { PAYMENT_TONE, PaymentNav } from "@/components/admin/PaymentNav";
import { PaymentActions, RetryRefund } from "@/components/admin/PaymentParts";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { StaffPaymentDetail } from "@/lib/payments/staff";

export const metadata: Metadata = { title: "Payment" };
export const dynamic = "force-dynamic";
const label = (s: string) => s.replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase());

export default async function PaymentDetailPage({ params }: { params: Promise<{ id: string }> }) {
  const staff = await requireStaff("payments.view");
  const { id } = await params;
  const res = await backend<StaffPaymentDetail>(`/staff/payments/${encodeURIComponent(id)}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const { payment: p, gateway: g, events, refunds } = res.data;
  const canVerify = staff.permissions.includes("payments.verify");
  const canRetry = staff.permissions.includes("refunds.approve");
  const rows: [string, React.ReactNode][] = [
    ["Reference", <span key="r" className="type-mono-sm">{p.reference}</span>],
    ["Customer", p.organization ?? "—"],
    ["Order / invoice", <span key="o" className="flex gap-3">{p.order_id ? <Link href={`/admin/orders/${p.order_id}`} className="text-primary hover:underline">{p.order_number}</Link> : null}{p.invoice_id ? <Link href={`/admin/billing/invoices/${p.invoice_id}`} className="text-primary hover:underline">{p.invoice_number}</Link> : null}{!p.order_id && !p.invoice_id ? "—" : null}</span>],
    ["Amount", `${p.currency} ${p.amount}`],
    ["Left to refund", `${p.currency} ${p.refundable}`],
    ["Provider", <span key="g">{g.name} · {g.test_mode ? "sandbox" : "live"} · health: {g.health_status}</span>],
    ["Provider says", p.provider_status ? `${p.provider_status}${p.provider_checked_at ? ` (asked ${formatDateTime(p.provider_checked_at)})` : ""}` : "Not asked yet"],
    ["Provider transaction", p.gateway_txn_id ?? "—"],
    ["Confirmed by", p.verification_method ? `${label(p.verification_method)}${p.verified_at ? ` at ${formatDateTime(p.verified_at)}` : ""}` : "—"],
    ["Attempt", `${p.attempt} · reconciliation checks: ${p.reconcile_attempts}`],
    ["Created", formatDateTime(p.created_at)],
  ];
  return (
    <>
      <PageHeader title={`Payment ${p.reference}`} description={p.failure_reason ?? undefined} />
      <PaymentNav active="/admin/payments" />
      <div className="mb-6 flex flex-wrap gap-2">
        <Badge tone={PAYMENT_TONE[p.status] ?? "neutral"} dot>{label(p.status)}</Badge>
        {p.livemode ? <Badge tone="danger">Live money</Badge> : <Badge tone="warning">Sandbox</Badge>}
        {p.needs_review ? <Badge tone="warning">Held for review</Badge> : null}
      </div>
      {p.needs_review && p.review_reason ? <p className="type-body mb-6 rounded-lg border border-warning bg-warning-soft p-3 text-ink">{p.review_reason}</p> : null}
      <div className="flex flex-col gap-6">
        <Section title="Details">
          <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">{rows.map(([k, v]) => <div key={k}><dt className="type-body-sm text-ink-muted">{k}</dt><dd className="type-body">{v}</dd></div>)}</dl>
          {Object.keys(p.provider_ids).length ? <p className="type-body-sm mt-3 text-ink-muted">Provider ids: {Object.entries(p.provider_ids).map(([k, v]) => `${k}: ${v}`).join(" · ")}</p> : null}
        </Section>
        {canVerify && (g.online || p.needs_review) ? <Section title="Actions" description="Asking the provider can only confirm what the provider itself reports. It never marks a payment paid on our say-so."><PaymentActions id={p.id} needsReview={p.needs_review} online={g.online} /></Section> : null}
        <Section title="Refunds">
          <Table caption="Refunds" head={["Created", "Amount", "To", "Status", "Provider", ""]} empty={refunds.length === 0 ? "No refunds on this payment." : undefined}>
            {refunds.map((r) => (
              <tr key={r.id} className="border-t border-line">
                <td className="type-body-sm px-4 py-3 text-ink-muted">{formatDateTime(r.created_at)}</td>
                <td className="type-body-sm px-4 py-3 tabular-nums">{r.currency} {r.amount}<span className="block text-ink-muted">{r.reason}</span></td>
                <td className="type-body-sm px-4 py-3">{label(r.destination)}</td>
                <td className="px-4 py-3"><Badge tone={r.status === "succeeded" ? "success" : r.status === "failed" || r.needs_review ? "danger" : "neutral"}>{label(r.status)}</Badge>{r.needs_review ? <span className="type-body-sm block text-danger">Held: check the provider’s dashboard before anything is sent again.</span> : null}</td>
                <td className="type-body-sm px-4 py-3">{r.gateway_ref ? <span className="type-mono-sm">{r.gateway_ref}</span> : "—"}{r.failure_reason ? <span className="block text-danger">{r.failure_reason}</span> : null}</td>
                <td className="px-4 py-3">{canRetry && r.status === "failed" && g.refunds_by_api ? <RetryRefund id={r.id} /> : null}</td>
              </tr>
            ))}
          </Table>
        </Section>
        <Section title="Provider notifications for this payment">
          <Table caption="Notifications" head={["Received", "Event", "Signature", "Result"]} empty={events.length === 0 ? "None received." : undefined}>
            {events.map((e) => (
              <tr key={e.id} className="border-t border-line">
                <td className="type-body-sm px-4 py-3 text-ink-muted">{formatDateTime(e.received_at)}</td>
                <td className="px-4 py-3"><span className="type-body-sm block">{e.type ?? "—"}</span><span className="type-mono-sm text-ink-muted">{e.event_id}</span></td>
                <td className="px-4 py-3">{e.signature_valid ? <Badge tone="success">Accepted</Badge> : <Badge tone="danger">Rejected</Badge>}</td>
                <td className="type-body-sm px-4 py-3">{e.error ? <span className="text-danger">{e.error}</span> : e.processed_at ? "Processed" : "Not processed"}</td>
              </tr>
            ))}
          </Table>
        </Section>
        {p.raw && Object.keys(p.raw).length ? <Section title="Last provider answer" description="Only the fields we keep; secrets and card data are never stored."><pre className="type-mono-sm overflow-x-auto rounded-md bg-surface-sunken p-3">{JSON.stringify(p.raw, null, 2)}</pre></Section> : null}
      </div>
    </>
  );
}
