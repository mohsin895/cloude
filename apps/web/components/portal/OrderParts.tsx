"use client";
import * as React from "react";
import { Alert, Button, Field, Input } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import type { OrderDetail, PaymentMethod } from "@/lib/api/orders";
import { cancelOrderAction, payOrderAction, reportTransferAction } from "@/lib/orders/actions";

/* Interactive parts of the order page: paying, reporting a bank transfer, cancelling. */

export function PayPanel({ order, methods }: { order: OrderDetail; methods: PaymentMethod[] }) {
  const [state, action] = useAction(payOrderAction);
  const [idem] = React.useState(() => crypto.randomUUID().replace(/-/g, ""));
  const preferred = methods.find((m) => m.code === order.payment_method)?.code ?? methods[0]?.code;
  return (
    <form action={action} className="flex flex-col gap-3">
      <FormAlert state={state} />
      <input type="hidden" name="order" value={order.id} />
      <input type="hidden" name="idempotency_key" value={idem} />
      <fieldset className="flex flex-col gap-2">
        <legend className="type-label mb-1 text-ink">Pay with</legend>
        {methods.map((m) => (
          <label key={m.code} className="type-body-sm flex items-center gap-2 text-ink">
            <input type="radio" name="method" value={m.code} defaultChecked={m.code === preferred} required />
            {m.name}{m.test_mode ? " (test)" : ""}{m.driver === "wallet" ? ` — balance ${((m.balance_minor ?? 0) / 100).toFixed(2)} ${order.currency}` : ""}
          </label>
        ))}
      </fieldset>
      <SubmitButton pendingLabel="Opening payment…">{order.payments.some((p) => p.status === "failed" || p.status === "cancelled") ? "Try again" : "Pay now"}</SubmitButton>
    </form>
  );
}

export function TransferPanel({ order }: { order: OrderDetail }) {
  const [state, action] = useAction(reportTransferAction);
  const p = order.open_payment;
  if (!p || p.method !== "bank_transfer") return null;
  return (
    <div className="flex flex-col gap-3">
      <div className="rounded-lg bg-surface-sunken p-4">
        <p className="type-label mb-2 text-ink">Bank transfer details</p>
        <pre className="type-body-sm whitespace-pre-wrap font-sans text-ink">{p.instructions}</pre>
        <p className="type-body-sm mt-3 text-ink">Payment reference: <strong className="font-mono" data-testid="payment-reference">{p.reference}</strong></p>
        <p className="type-caption mt-1 text-ink-muted">Put this reference in the transfer description so we can match it.</p>
      </div>
      {p.reported ? (
        <Alert tone="info" title="Transfer reported">We’re checking it against our bank statement and will email you when it’s confirmed.</Alert>
      ) : (
        <form action={action} className="flex flex-col gap-3">
          <FormAlert state={state} />
          <input type="hidden" name="order" value={order.id} />
          <input type="hidden" name="payment" value={p.id} />
          <Field label="Your bank’s transaction reference" hint="After you’ve made the transfer, tell us its reference.">
            <Input name="reference" required minLength={3} maxLength={115} />
          </Field>
          <SubmitButton variant="secondary">I’ve made the transfer</SubmitButton>
        </form>
      )}
    </div>
  );
}

export function CancelOrder({ orderId }: { orderId: string }) {
  const [state, action] = useAction(cancelOrderAction);
  const [confirm, setConfirm] = React.useState(false);
  if (state.status === "ok") return <Alert tone="success" title="Cancelled">{state.message}</Alert>;
  return confirm ? (
    <form action={action} className="flex flex-wrap items-center gap-2">
      <FormAlert state={state} />
      <input type="hidden" name="order" value={orderId} />
      <span className="type-body-sm text-ink">Cancel this order?</span>
      <SubmitButton variant="danger" size="sm">Yes, cancel it</SubmitButton>
      <Button type="button" variant="ghost" size="sm" onClick={() => setConfirm(false)}>Keep it</Button>
    </form>
  ) : <Button type="button" variant="ghost" size="sm" onClick={() => setConfirm(true)}>Cancel order</Button>;
}
