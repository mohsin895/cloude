import type { Metadata } from "next";
import Link from "next/link";
import { Alert, buttonVariants } from "@nelsis/ui";
import { backend } from "@/lib/auth/backend";
import { getActiveOrg } from "@/lib/portal/org";
import { AutoRefresh } from "@/components/portal/AutoRefresh";

export const metadata: Metadata = { title: "Payment", robots: { index: false } };
export const dynamic = "force-dynamic";

/* Where the customer lands after the payment page. We ask Laravel to check with the provider; the
   query string (status, amounts) is never trusted — only the provider's validation id is passed on. */
export default async function PaymentReturn({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<Record<string, string>> }) {
  const { id } = await params;
  const q = await searchParams;
  const active = await getActiveOrg();
  if (!active || !q.payment) return <Alert tone="warning" title="Nothing to check">Open the order to see its payment status. <Link href={`/account/orders/${id}`} className="underline">Go to the order</Link></Alert>;
  const r = await backend<{ payment: { status: string; failure_reason: string | null }; order: { status: string; number: string } }>(
    `/organizations/${active.org.id}/orders/${encodeURIComponent(id)}/payments/${encodeURIComponent(q.payment)}/check`,
    { auth: "customer", method: "POST", body: { params: q.val_id ? { val_id: q.val_id } : {} } },
  );
  const order = `/account/orders/${id}`;
  if (!r.ok) return <Alert tone="danger" title="We couldn’t check the payment">{r.problem.detail} <Link href={order} className="underline">Go to the order</Link></Alert>;
  const { payment } = r.data;

  return (
    <div className="mx-auto max-w-xl py-10" data-testid="payment-result" data-status={payment.status}>
      {payment.status === "succeeded" ? (
        <Alert tone="success" title="Payment confirmed">Thank you. Order {r.data.order.number} is paid and we’re setting up your services.</Alert>
      ) : payment.status === "failed" || payment.status === "cancelled" ? (
        <Alert tone={payment.status === "failed" ? "danger" : "warning"} title={payment.status === "failed" ? "The payment didn’t go through" : "Payment cancelled"}>
          {payment.failure_reason ?? "No money was taken."} Your order is still open, so you can try again.
        </Alert>
      ) : q.cancelled === "1" ? (
        <Alert tone="warning" title="Payment not completed">You left the payment page before paying, so no money was taken. If you did pay, we’ll confirm it with the provider and email you. Your order is still open, so you can try again.</Alert>
      ) : (
        <>
          <Alert tone="info" title="Confirming your payment">We’re waiting for the payment provider to confirm. This page updates by itself; you can also leave — we’ll email you.</Alert>
          <AutoRefresh seconds={5} />
        </>
      )}
      <Link href={order} className={buttonVariants({ className: "mt-6" })}>{payment.status === "failed" || payment.status === "cancelled" ? "Try again" : "View your order"}</Link>
    </div>
  );
}
