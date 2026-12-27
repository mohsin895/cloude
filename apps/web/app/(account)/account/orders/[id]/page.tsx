import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Alert, Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Back, Denied, KeyValues, Unavailable } from "@/components/portal/Bits";
import { CancelOrder, PayPanel, TransferPanel } from "@/components/portal/OrderParts";
import { formatDateTime } from "@/lib/auth/format";
import { money } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import { PurchaseEvent } from "@/components/consent/ConsentManager";
import { getTracking } from "@/lib/api/endpoints";
import { ORDER_STATUS_TONE, PERIOD_LABEL, type OrderDetail } from "@/lib/api/orders";

export const metadata: Metadata = { title: "Order" };
export const dynamic = "force-dynamic";

const STEPS = [
  { key: "placed", label: "Placed" },
  { key: "paid", label: "Paid" },
  { key: "provisioning", label: "Setting up" },
  { key: "active", label: "Active" },
];
function stepIndex(status: string): number {
  return { pending: 0, awaiting_payment: 0, paid: 1, processing: 2, provisioning: 2, failed: 2, active: 3 }[status] ?? -1;
}
const ITEM_STATUS: Record<string, string> = { pending: "Waiting for payment", provisioning: "Being set up", active: "Active", failed: "Needs attention", cancelled: "Cancelled" };
const PAY_STATUS: Record<string, string> = { initiated: "Started", pending: "Waiting", succeeded: "Confirmed", failed: "Failed", cancelled: "Cancelled", refunded: "Refunded", partially_refunded: "Partly refunded" };

export default async function OrderPage({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<Record<string, string>> }) {
  const { id } = await params;
  const q = await searchParams;
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view") && !active.can("services.view")) return <><PageHeader title="Order" /><Denied what="orders" /></>;
  const res = await portal<OrderDetail>(active.org.id, `orders/${encodeURIComponent(id)}`);
  if (!res.ok) { if (res.status === 404) notFound(); return <><PageHeader title="Order" /><Unavailable detail={res.problem.detail} /></>; }
  const o = res.data;
  const step = stepIndex(o.status);
  const tracking = await getTracking();
  const methods = o.payment_methods ?? [];

  return (
    <>
      <Back href="/account/orders" label="Orders" />
      <PageHeader title={`Order ${o.number}`} description={`Placed ${formatDateTime(o.placed_at)}`}
        action={<Badge tone={ORDER_STATUS_TONE[o.status] ?? "neutral"} dot data-testid="order-status">{o.status_label}</Badge>} />

      {o.paid_at && tracking.ok && tracking.data.enabled ? <PurchaseEvent orderId={o.id} number={o.number} currency={o.currency} minor={o.total_minor} ids={{ gtm_id: tracking.data.gtm_id, ga4_id: tracking.data.ga4_id, google_ads_id: tracking.data.google_ads_id, meta_pixel_id: tracking.data.meta_pixel_id }} /> : null}
      {q.placed ? <Alert tone="success" title="Thank you — your order is placed" className="mb-4">We’ve emailed a confirmation. {o.can_pay ? "Pay below to start setting up your services." : ""}</Alert> : null}
      {q.paid ? <Alert tone="success" title="Payment confirmed" className="mb-4">We’re setting up your services now.</Alert> : null}
      {q.payment_error ? <Alert tone="danger" title="The payment didn’t start" className="mb-4">{q.payment_error} Your order is saved — try again below.</Alert> : null}
      {o.on_hold ? <Alert tone="warning" title="Under review" className="mb-4">Our team is reviewing this order and will contact you if we need anything.</Alert> : null}
      {o.status === "failed" ? <Alert tone="danger" title="Something couldn’t be set up" className="mb-4">Our team has been alerted and will contact you. You won’t be charged for anything we can’t deliver.</Alert> : null}

      {step >= 0 ? (
        <ol className="mb-8 grid grid-cols-4 gap-2" aria-label="Order progress">
          {STEPS.map((s, i) => (
            <li key={s.key} className="flex flex-col gap-2" aria-current={i === step ? "step" : undefined}>
              <span className={`h-1.5 rounded-full ${i <= step ? (o.status === "failed" && i === step ? "bg-danger" : "bg-primary") : "bg-line"}`} />
              <span className={`type-caption ${i <= step ? "text-ink" : "text-ink-subtle"}`}>{s.label}</span>
            </li>
          ))}
        </ol>
      ) : null}

      <div className="grid gap-6 lg:grid-cols-[1fr_340px]">
        <div className="flex flex-col gap-6">
          <section className="rounded-xl border border-line bg-surface">
            <h2 className="type-heading-sm border-b border-line px-5 py-4 text-ink">Items</h2>
            <ul>
              {o.items.map((i) => (
                <li key={i.id} className="border-b border-line px-5 py-4 last:border-b-0" data-testid="order-item">
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div><p className="type-label text-ink">{i.description}</p>
                      <p className="type-body-sm text-ink-muted">{[i.cycle ? `Every ${PERIOD_LABEL[i.cycle] ?? i.cycle}` : i.years ? `${i.years} year${i.years === 1 ? "" : "s"}` : null, i.location, i.quantity > 1 ? `× ${i.quantity}` : null].filter(Boolean).join(" · ")}</p></div>
                    <div className="text-right"><p className="type-body-md tabular-nums text-ink">{money(i.total_minor, o.currency)}</p><p className="type-caption text-ink-muted">{ITEM_STATUS[i.status] ?? i.status}</p></div>
                  </div>
                  {i.services.length && i.status === "active" ? <p className="type-body-sm mt-2"><Link href={`/account/service/${i.services[0]!.id}`} className="text-primary hover:underline">Manage service</Link></p> : null}
                </li>
              ))}
            </ul>
            <dl className="type-body-sm space-y-1 border-t border-line px-5 py-4">
              {o.discount_minor ? <div className="flex justify-between text-success"><dt>Discounts{o.coupon_code ? ` (${o.coupon_code})` : ""}</dt><dd>−{money(o.discount_minor, o.currency)}</dd></div> : null}
              <div className="flex justify-between"><dt className="text-ink-muted">Tax</dt><dd className="tabular-nums">{money(o.tax_minor, o.currency)}</dd></div>
              <div className="flex justify-between"><dt className="type-label text-ink">Total</dt><dd className="type-label tabular-nums text-ink">{money(o.total_minor, o.currency)}</dd></div>
              <div className="flex justify-between text-ink-muted"><dt>Renews at</dt><dd className="tabular-nums">{money(o.renewal_total_minor, o.currency)}</dd></div>
            </dl>
          </section>

          <section className="rounded-xl border border-line bg-surface p-5">
            <h2 className="type-heading-sm mb-4 text-ink">History</h2>
            <ol className="flex flex-col gap-3">
              {[...o.timeline].reverse().map((t, n) => (
                <li key={n} className="type-body-sm flex gap-3"><span className="w-36 shrink-0 text-ink-muted">{formatDateTime(t.at)}</span><span className="text-ink">{t.message}</span></li>
              ))}
            </ol>
          </section>
        </div>

        <aside className="flex flex-col gap-6">
          {o.can_pay && o.can_manage ? (
            <section className="rounded-xl border border-primary/30 bg-surface p-5">
              <h2 className="type-heading-sm mb-1 text-ink">Payment</h2>
              <p className="type-body-sm mb-4 text-ink-muted">{money(o.total_minor, o.currency)} due{o.payment_due_at ? ` by ${formatDateTime(o.payment_due_at)}` : ""}. Unpaid orders are cancelled after that.</p>
              {o.open_payment?.method === "bank_transfer" ? <TransferPanel order={o} /> : null}
              {methods.length ? <div className={o.open_payment?.method === "bank_transfer" ? "mt-4 border-t border-line pt-4" : ""}><PayPanel order={o} methods={methods} /></div> : <p className="type-body-sm text-ink-muted">No payment method is available right now. Contact our billing team.</p>}
            </section>
          ) : o.open_payment?.method === "bank_transfer" && o.can_manage ? (
            <section className="rounded-xl border border-line bg-surface p-5"><h2 className="type-heading-sm mb-4 text-ink">Payment</h2><TransferPanel order={o} /></section>
          ) : null}

          {o.payments.length ? (
            <section className="rounded-xl border border-line bg-surface p-5">
              <h2 className="type-heading-sm mb-3 text-ink">Payment attempts</h2>
              <ul className="flex flex-col gap-2">
                {o.payments.map((p) => (
                  <li key={p.id} className="type-body-sm flex justify-between gap-2">
                    <span><span className="text-ink">{p.gateway ?? p.method}</span><span className="block text-ink-muted">{formatDateTime(p.created_at)}{p.failure_reason && p.status !== "succeeded" ? ` · ${p.failure_reason}` : ""}</span></span>
                    <span className="text-right text-ink">{PAY_STATUS[p.status] ?? p.status}</span>
                  </li>
                ))}
              </ul>
            </section>
          ) : null}

          <section className="rounded-xl border border-line bg-surface p-5">
            <h2 className="type-heading-sm mb-3 text-ink">Details</h2>
            <KeyValues items={[
              ["Invoice", o.invoice ? <Link key="i" href={`/account/billing/invoices/${o.invoice.id}`} className="text-primary hover:underline">{o.invoice.number}</Link> : "—"],
              ["Billing to", [o.company?.name, o.billing_address.line1, o.billing_address.city, o.billing_address.country].filter(Boolean).join(", ")],
              ["Contact", `${o.contact.name ?? ""} · ${o.contact.email ?? ""}`],
              ["Terms accepted", `Version ${o.terms.version}, ${formatDateTime(o.terms.accepted_at)}`],
            ]} />
            {o.can_cancel && o.can_manage ? <div className="mt-4"><CancelOrder orderId={o.id} /></div> : null}
          </section>
        </aside>
      </div>
    </>
  );
}
