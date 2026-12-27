import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { buttonVariants, Icon } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader } from "@/components/auth/PageHeader";
import { InvoiceTransfer, PayInvoiceForm, ResendInvoice } from "@/components/billing/PortalBilling";
import { Back, Denied, Status, Unavailable } from "@/components/portal/Bits";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { KIND_LABEL, type PayMethod } from "@/lib/billing/types";
import { money } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { InvoiceDetail } from "@/lib/portal/types";
import { PrintButton } from "./PrintButton";

export const metadata: Metadata = { title: "Invoice" };
export const dynamic = "force-dynamic";

function Address({ a }: { a: Record<string, string> | null | undefined }) {
  if (!a) return null;
  return <>{["name", "line1", "line2", "city", "postal_code", "country_code", "country"].map((k) => a[k]).filter(Boolean).map((l, i) => <span key={i} className="block">{l}</span>)}</>;
}

export default async function InvoicePage({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<Record<string, string>> }) {
  const { id } = await params;
  const q = await searchParams;
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("billing.view")) return <Denied what="invoices" />;
  const res = await portal<InvoiceDetail>(active.org.id, `billing/invoices/${id}`);
  if (!res.ok) { if (res.status === 404) notFound(); return <Unavailable detail={res.problem.detail} />; }
  const i = res.data;
  const m = (v: number) => money(v, i.currency);
  const open = i.balance_minor > 0 && ["unpaid", "partially_paid", "overdue"].includes(i.status);
  const credits = i.credit_notes ?? [];

  return (
    <>
      <div className="print:hidden"><Back href="/account/billing/invoices" label="Invoices" /></div>
      <PageHeader title={`Invoice ${i.number}`}
        description={<span className="inline-flex flex-wrap items-center gap-2"><Status value={i.status} />{i.kind ? <span>{KIND_LABEL[i.kind] ?? i.kind}</span> : null}<span>Issued {formatDate(i.issued_at)} · due {formatDate(i.due_at)}</span></span>}
        action={<span className="flex flex-wrap gap-2 print:hidden">
          <a href={`/account/billing/document?kind=invoice&id=${i.id}`} className={buttonVariants({ variant: "secondary", size: "sm" })} data-testid="invoice-pdf"><Icon name="download" /> PDF</a>
          <PrintButton />
        </span>} />

      {q.paid ? <Notice tone="success" className="mb-6 print:hidden">Payment confirmed. Thank you.</Notice> : null}
      {q.upgrade ? <Notice tone="info" className="mb-6 print:hidden">Your new plan applies as soon as this invoice is paid.</Notice> : null}
      {q.deposit && open ? <Notice tone="info" className="mb-6 print:hidden">The funds are added to your balance once this payment is confirmed.</Notice> : null}

      {open ? (
        <section className="mb-6 grid gap-4 rounded-xl border border-line bg-surface p-5 print:hidden lg:grid-cols-2" aria-label="Payment">
          <div>
            <p className={`type-label mb-1 ${i.status === "overdue" ? "text-danger" : "text-ink"}`}>{m(i.balance_minor)} {i.status === "overdue" ? "is overdue" : "is due"} {i.due_at ? `by ${formatDate(i.due_at)}` : ""}</p>
            {i.order_id ? <p className="type-body-sm text-ink-muted">This invoice belongs to an order. <Link href={`/account/orders/${i.order_id}`} className="underline">Pay it from the order</Link>.</p>
              : !i.can_manage ? <p className="type-body-sm text-ink-muted">Ask an owner or billing member of this organisation to pay it.</p>
              : i.open_payment?.method === "bank_transfer" ? <InvoiceTransfer invoice={i.id} payment={i.open_payment} />
              : <PayInvoiceForm invoice={i.id} methods={i.payment_methods as PayMethod[]} currency={i.currency} balanceMinor={i.balance_minor} />}
          </div>
          <div className="type-body-sm text-ink-muted">
            <p>Payments are recorded only after the payment provider confirms them. Paying the same invoice twice is not possible: a second attempt is refused.</p>
            <div className="mt-3"><ResendInvoice invoice={i.id} /></div>
          </div>
        </section>
      ) : null}

      <article className="rounded-xl border border-line bg-surface p-6 sm:p-8 print:border-0 print:p-0" aria-label={`Invoice ${i.number}`}>
        <div className="mb-8 grid gap-6 sm:grid-cols-2">
          <div><p className="type-overline mb-1 text-ink-subtle">From</p><p className="type-body-md text-ink"><strong>{i.issuer?.legal_name ?? "Nelsis Limited"}</strong><Address a={i.issuer?.address} />{i.issuer?.tax_number ? <span className="block">Tax no. {i.issuer.tax_number}</span> : null}</p></div>
          <div><p className="type-overline mb-1 text-ink-subtle">Billed to</p><p className="type-body-md text-ink"><Address a={i.billing_address} /></p></div>
        </div>
        {i.period_start ? <p className="type-body-sm mb-4 text-ink-muted">Service period {formatDate(i.period_start)} – {formatDate(i.period_end ?? null)}</p> : null}
        <div className="overflow-x-auto">
          <table className="type-body-sm w-full">
            <caption className="sr-only">Invoice lines</caption>
            <thead><tr className="border-b border-line text-left text-ink-muted"><th scope="col" className="type-overline py-2 pr-4">Description</th><th scope="col" className="type-overline py-2 pr-4">Period</th><th scope="col" className="type-overline py-2 pr-4 text-right">Qty</th><th scope="col" className="type-overline py-2 pr-4 text-right">Unit</th><th scope="col" className="type-overline py-2 pr-4 text-right">Tax</th><th scope="col" className="type-overline py-2 text-right">Total</th></tr></thead>
            <tbody className="divide-y divide-line">
              {i.lines.map((l, k) => (
                <tr key={k}><td className="py-3 pr-4 text-ink">{l.description}</td><td className="whitespace-nowrap py-3 pr-4 text-ink-muted">{l.period_start ? `${formatDate(l.period_start)} – ${formatDate(l.period_end)}` : "—"}</td><td className="py-3 pr-4 text-right tabular-nums">{l.quantity}</td><td className="whitespace-nowrap py-3 pr-4 text-right tabular-nums">{m(l.unit_amount_minor)}</td><td className="whitespace-nowrap py-3 pr-4 text-right tabular-nums">{m(l.tax_minor)}{l.tax_rate_percent ? <span className="block text-ink-muted">{Number(l.tax_rate_percent)}%</span> : null}</td><td className="whitespace-nowrap py-3 text-right tabular-nums text-ink">{m(l.total_minor)}</td></tr>
              ))}
            </tbody>
          </table>
        </div>
        <div className="mt-6 grid gap-6 sm:grid-cols-2">
          <div>
            {i.tax_breakdown?.length ? (
              <table className="type-body-sm w-full max-w-sm" data-testid="tax-breakdown">
                <caption className="type-overline mb-2 text-left text-ink-subtle">Tax breakdown</caption>
                <thead><tr className="text-left text-ink-muted"><th scope="col" className="py-1 pr-3 font-normal">Tax</th><th scope="col" className="py-1 pr-3 text-right font-normal">Taxable</th><th scope="col" className="py-1 text-right font-normal">Tax</th></tr></thead>
                <tbody>{i.tax_breakdown.map((t, k) => <tr key={k} className="border-t border-line"><td className="py-1 pr-3">{t.name} {t.rate_percent}%{t.inclusive ? " (incl.)" : ""}</td><td className="py-1 pr-3 text-right tabular-nums">{m(t.taxable_minor)}</td><td className="py-1 text-right tabular-nums">{m(t.tax_minor)}</td></tr>)}</tbody>
              </table>
            ) : null}
          </div>
          <dl className="type-body-md ml-auto grid w-full max-w-xs grid-cols-2 gap-y-1">
            <dt className="text-ink-muted">Subtotal</dt><dd className="text-right tabular-nums">{m(i.subtotal_minor)}</dd>
            <dt className="text-ink-muted">Tax</dt><dd className="text-right tabular-nums">{m(i.tax_minor)}</dd>
            <dt className="type-label border-t border-line pt-2 text-ink">Total</dt><dd className="type-label border-t border-line pt-2 text-right tabular-nums text-ink">{m(i.total_minor)}</dd>
            {i.credited_minor ? <><dt className="text-ink-muted">Credited</dt><dd className="text-right tabular-nums">−{m(i.credited_minor)}</dd></> : null}
            <dt className="text-ink-muted">Paid</dt><dd className="text-right tabular-nums">{m(i.total_minor - i.balance_minor - (i.credited_minor ?? 0))}</dd>
            <dt className="type-label text-ink">Balance due</dt><dd className="type-label text-right tabular-nums text-ink" data-testid="invoice-balance">{m(i.balance_minor)}</dd>
          </dl>
        </div>
        {i.payments.length ? (
          <div className="mt-8"><p className="type-overline mb-2 text-ink-subtle">Payments</p>
            <ul className="type-body-sm divide-y divide-line">{i.payments.map((p) => <li key={p.id} className="flex justify-between gap-3 py-2"><span>{p.at ? formatDateTime(p.at) : "Pending"} · {(p.method ?? "payment").replace(/_/g, " ")} · <Status value={p.status} /></span><span className="tabular-nums">{m(p.amount_minor)}</span></li>)}</ul>
          </div>
        ) : null}
        {credits.length ? (
          <div className="mt-8"><p className="type-overline mb-2 text-ink-subtle">Credit notes</p>
            <ul className="type-body-sm divide-y divide-line">{credits.map((c) => (
              <li key={c.id} className="flex flex-wrap justify-between gap-3 py-2">
                <span>{c.number} · {formatDate(c.issued_at)} · {c.reason}{c.applied_to === "wallet" ? " (added to your balance)" : c.applied_to === "refund" ? " (refunded)" : ""}</span>
                <span className="flex items-center gap-3"><span className="tabular-nums">−{m(c.total_minor)}</span><a href={`/account/billing/document?kind=credit-note&id=${c.id}`} className="text-primary underline print:hidden">PDF</a></span>
              </li>
            ))}</ul>
          </div>
        ) : null}
      </article>
    </>
  );
}
