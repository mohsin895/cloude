"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button, Checkbox, Field, Input, Select, Textarea } from "@nelsis/ui";
import type { FormState } from "@/lib/auth/form";
import { staffMutate } from "@/app/admin/(console)/catalog/actions";

/* Order console forms that take money: amounts are typed as decimals and sent as minor units. */

function toMinor(v: string, digits = 2): number | null {
  if (!/^\d+(\.\d{1,2})?$/.test(v.trim())) return null;
  const [a, b = ""] = v.trim().split(".");
  return Number(a) * 10 ** digits + Number((b + "00").slice(0, digits));
}

function Status({ state }: { state: FormState }) {
  if (state.status === "idle") return null;
  const msg = state.status === "error" ? Object.values(state.fieldErrors ?? {})[0] ?? state.message : state.message;
  return <p role={state.status === "error" ? "alert" : "status"} className={`type-body-sm ${state.status === "error" ? "text-danger" : "text-success"}`}>{msg}</p>;
}

function useSubmit() {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const send = (path: string, body: Record<string, unknown>) => start(async () => {
    const r = await staffMutate("orders", path, "POST", body);
    setState(r);
    if (r.status === "ok") router.refresh();
  });
  return { state, pending, send, setState };
}

export function ConfirmTransferForm({ order, payment, expectedMinor, currency }: { order: string; payment: string; expectedMinor: number; currency: string }) {
  const { state, pending, send, setState } = useSubmit();
  const [amount, setAmount] = React.useState((expectedMinor / 100).toFixed(2));
  const [ref, setRef] = React.useState("");
  const [confirm, setConfirm] = React.useState(false);
  return (
    <form className="mt-3 flex flex-col gap-3 rounded-lg bg-surface-sunken p-4" onSubmit={(e) => {
      e.preventDefault();
      const minor = toMinor(amount);
      if (minor === null) return setState({ status: "error", message: "Enter the amount received, e.g. 1667.50." });
      send(`${order}/payments/${payment}/confirm`, { amount_minor: minor, bank_reference: ref, confirm });
    }}>
      <Status state={state} />
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label={`Amount received (${currency})`} hint="As shown on the bank statement."><Input value={amount} onChange={(e) => setAmount(e.target.value)} inputMode="decimal" required /></Field>
        <Field label="Bank statement reference"><Input value={ref} onChange={(e) => setRef(e.target.value)} required minLength={3} /></Field>
      </div>
      <Checkbox checked={confirm} onChange={(e) => setConfirm(e.target.checked)} label="I have checked the bank statement and the money has arrived" />
      <Button type="submit" size="sm" loading={pending} disabled={!confirm}>Confirm payment</Button>
    </form>
  );
}

export function RefundRequestForm({ order, payment, refundableMinor, currency }: { order: string; payment: string; refundableMinor: number; currency: string }) {
  const { state, pending, send, setState } = useSubmit();
  const [amount, setAmount] = React.useState((refundableMinor / 100).toFixed(2));
  const [reason, setReason] = React.useState("");
  const [destination, setDestination] = React.useState("original_method");
  return (
    <form className="mt-3 flex flex-col gap-3 rounded-lg bg-surface-sunken p-4" onSubmit={(e) => {
      e.preventDefault();
      const minor = toMinor(amount);
      if (minor === null) return setState({ status: "error", message: "Enter an amount such as 500.00." });
      send(`${order}/refunds`, { payment_id: payment, amount_minor: minor, reason, destination });
    }}>
      <Status state={state} />
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label={`Amount (${currency})`} hint={`Up to ${(refundableMinor / 100).toFixed(2)}`}><Input value={amount} onChange={(e) => setAmount(e.target.value)} inputMode="decimal" required /></Field>
        <Field label="Refund to"><Select value={destination} onChange={(e) => setDestination(e.target.value)}><option value="original_method">Original payment method</option><option value="wallet">Account balance</option></Select></Field>
      </div>
      <Field label="Reason"><Textarea value={reason} onChange={(e) => setReason(e.target.value)} required minLength={5} rows={2} /></Field>
      <p className="type-caption text-ink-muted">A different person with refund approval must approve it. Nothing is sent until then.</p>
      <Button type="submit" size="sm" variant="secondary" loading={pending}>Request refund</Button>
    </form>
  );
}
