import type { Metadata } from "next";
import Link from "next/link";
import { Alert, buttonVariants } from "@nelsis/ui";
import { AutoRefresh } from "@/components/portal/AutoRefresh";
import { backend } from "@/lib/auth/backend";
import { getActiveOrg } from "@/lib/portal/org";

export const metadata: Metadata = { title: "Payment", robots: { index: false } };
export const dynamic = "force-dynamic";

/* Where the customer lands after paying an invoice. Laravel asks the provider what happened; the
   query string is never trusted, only the provider's validation id is passed on. */
export default async function InvoicePaymentReturn({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<Record<string, string>> }) {
  const { id } = await params;
  const q = await searchParams;
  const active = await getActiveOrg();
  const back = `/account/billing/invoices/${id}`;
  if (!active || !q.payment || !/^[0-9a-z]{26}$/.test(id)) return <Alert tone="warning" title="Nothing to check">Open the invoice to see its status. <Link href={back} className="underline">Go to the invoice</Link></Alert>;
  const r = await backend<{ payment: { status: string; failure_reason: string | null }; invoice: { number: string; status: string; kind: string } }>(
    `/organizations/${active.org.id}/billing/invoices/${id}/payments/${encodeURIComponent(q.payment)}/check`,
    { auth: "customer", method: "POST", body: { params: q.val_id ? { val_id: q.val_id } : {} } },
  );
  if (!r.ok) return <Alert tone="danger" title="We couldn’t check the payment">{r.problem.detail} <Link href={back} className="underline">Go to the invoice</Link></Alert>;
  const { payment, invoice } = r.data;
  const deposit = invoice.kind === "deposit";
  return (
    <div className="mx-auto max-w-xl py-10" data-testid="payment-result" data-status={payment.status}>
      {payment.status === "succeeded" ? (
        <Alert tone="success" title="Payment confirmed">{deposit ? "The funds have been added to your account balance." : `Invoice ${invoice.number} is paid. Thank you.`}</Alert>
      ) : payment.status === "failed" || payment.status === "cancelled" ? (
        <Alert tone={payment.status === "failed" ? "danger" : "warning"} title={payment.status === "failed" ? "The payment didn’t go through" : "Payment cancelled"}>{payment.failure_reason ?? "No money was taken."} You can try again from the invoice.</Alert>
      ) : q.cancelled === "1" ? (
        <Alert tone="warning" title="Payment not completed">You left the payment page before paying, so no money was taken. If you did pay, we’ll confirm it with the provider and email you. You can try again from the invoice.</Alert>
      ) : (
        <><Alert tone="info" title="Confirming your payment">We’re waiting for the payment provider to confirm. This page updates by itself.</Alert><AutoRefresh seconds={5} /></>
      )}
      <Link href={deposit && payment.status === "succeeded" ? "/account/billing/wallet" : back} className={buttonVariants({ className: "mt-6" })}>{deposit && payment.status === "succeeded" ? "View your balance" : "View the invoice"}</Link>
    </div>
  );
}
