"use client";
import * as React from "react";
import { Alert, Button, Checkbox, Field, Input, Select } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { addFundsAction, billingSettingsAction, cancelScheduleAction, changePlanAction, payInvoiceAction, reportInvoiceTransferAction, resendInvoiceAction } from "@/lib/billing/actions";
import type { ChangePreview, OpenPayment, PayMethod } from "@/lib/billing/types";
import { money } from "@/lib/portal/format";

/* Interactive parts of the customer billing pages. Each money-moving form mints its Idempotency-Key
   once, when it is rendered, so resubmitting the same form can never charge twice. */

function useKey() {
  const [k] = React.useState(() => crypto.randomUUID().replace(/-/g, ""));
  return k;
}

export function PayInvoiceForm({ invoice, methods, currency, balanceMinor }: { invoice: string; methods: PayMethod[]; currency: string; balanceMinor: number }) {
  const [state, action] = useAction(payInvoiceAction);
  const key = useKey();
  const usable = methods.filter((m) => m.driver !== "wallet" || (m.balance_minor ?? 0) >= balanceMinor);
  const preferred = usable.find((m) => m.driver === "wallet")?.code ?? usable[0]?.code;
  if (!methods.length) return <p className="type-body-sm text-ink-muted">No online payment method is available for {currency} right now. Contact billing support to pay by bank transfer.</p>;
  return (
    <form action={action} className="flex flex-col gap-3" data-testid="pay-invoice">
      <FormAlert state={state} />
      <input type="hidden" name="invoice" value={invoice} />
      <input type="hidden" name="idempotency_key" value={key} />
      <fieldset className="flex flex-col gap-2">
        <legend className="type-label mb-1 text-ink">Pay {money(balanceMinor, currency)} with</legend>
        {methods.map((m) => {
          const short = m.driver === "wallet" && (m.balance_minor ?? 0) < balanceMinor;
          return (
            <label key={m.code} className={`type-body-sm flex items-center gap-2 ${short ? "text-ink-subtle" : "text-ink"}`}>
              <input type="radio" name="method" value={m.code} defaultChecked={m.code === preferred} disabled={short} required />
              {m.name}{m.test_mode ? " (test)" : ""}
              {m.driver === "wallet" ? <span className="text-ink-muted">— balance {money(m.balance_minor ?? 0, currency)}{short ? ", not enough" : ""}</span> : null}
            </label>
          );
        })}
      </fieldset>
      <SubmitButton pendingLabel="Starting payment…" disabled={!usable.length}>Pay now</SubmitButton>
    </form>
  );
}

export function InvoiceTransfer({ invoice, payment }: { invoice: string; payment: OpenPayment }) {
  const [state, action] = useAction(reportInvoiceTransferAction);
  if (payment.method !== "bank_transfer") return null;
  return (
    <div className="flex flex-col gap-3">
      <div className="rounded-lg bg-surface-sunken p-4">
        <p className="type-label mb-2 text-ink">Bank transfer details</p>
        <pre className="type-body-sm whitespace-pre-wrap font-sans text-ink">{payment.instructions}</pre>
        <p className="type-body-sm mt-3 text-ink">Payment reference: <strong className="font-mono" data-testid="payment-reference">{payment.reference}</strong></p>
      </div>
      {payment.reported || state.status === "ok" ? (
        <Alert tone="info" title="Transfer reported">We’re checking it against our bank statement and will email you when it’s confirmed.</Alert>
      ) : (
        <form action={action} className="flex flex-col gap-3">
          <FormAlert state={state} />
          <input type="hidden" name="invoice" value={invoice} /><input type="hidden" name="payment" value={payment.id} />
          <Field label="Your bank’s transaction reference"><Input name="reference" required minLength={3} maxLength={115} /></Field>
          <SubmitButton variant="secondary">I’ve made the transfer</SubmitButton>
        </form>
      )}
    </div>
  );
}

export function ResendInvoice({ invoice }: { invoice: string }) {
  const [state, action] = useAction(resendInvoiceAction);
  return (
    <form action={action} className="flex items-center gap-2">
      <input type="hidden" name="invoice" value={invoice} />
      <SubmitButton variant="ghost" size="sm" pendingLabel="Sending…">Email it again</SubmitButton>
      {state.status !== "idle" ? <span role="status" className={`type-body-sm ${state.status === "error" ? "text-danger" : "text-ink-muted"}`}>{state.message}</span> : null}
    </form>
  );
}

export function AddFundsForm({ currencies, methods, limits }: { currencies: string[]; methods: PayMethod[]; limits: Record<string, [number, number]> }) {
  const [state, action] = useAction(addFundsAction);
  const key = useKey();
  const [cur, setCur] = React.useState(currencies[0] ?? "BDT");
  const usable = methods.filter((m) => m.driver !== "wallet");
  if (!usable.length) return <p className="type-body-sm text-ink-muted">Online top-ups need a payment method to be connected. Contact billing support to add credit by bank transfer.</p>;
  const [min, max] = limits[cur] ?? [0, 0];
  return (
    <form action={action} className="flex flex-col gap-4" data-testid="add-funds">
      <FormAlert state={state} />
      <input type="hidden" name="idempotency_key" value={key} />
      <div className="grid gap-3 sm:grid-cols-3">
        <Field label="Currency"><Select name="currency" value={cur} onChange={(e) => setCur(e.target.value)}>{currencies.map((c) => <option key={c} value={c}>{c}</option>)}</Select></Field>
        <Field label="Amount" error={state.fieldErrors?.amount} hint={min ? `Between ${money(min, cur)} and ${money(max, cur)}.` : undefined} className="sm:col-span-2">
          <Input name="amount" inputMode="decimal" required placeholder="2500" />
        </Field>
      </div>
      <fieldset className="flex flex-col gap-2">
        <legend className="type-label mb-1 text-ink">Pay with</legend>
        {usable.map((m, i) => <label key={m.code} className="type-body-sm flex items-center gap-2 text-ink"><input type="radio" name="method" value={m.code} defaultChecked={i === 0} required />{m.name}{m.test_mode ? " (test)" : ""}</label>)}
      </fieldset>
      <p className="type-caption text-ink-muted">You’ll get an invoice for the top-up. The credit appears in your balance once the payment is confirmed by the provider.</p>
      <SubmitButton pendingLabel="Starting payment…">Add funds</SubmitButton>
    </form>
  );
}

export function PlanChangeConfirm({ subscription, preview, canSchedule }: { subscription: string; preview: ChangePreview; canSchedule: boolean }) {
  const [state, action] = useAction(changePlanAction);
  const key = useKey();
  const m = (v: number) => money(v, preview.currency);
  const up = preview.direction === "upgrade";
  return (
    <form action={action} className="flex flex-col gap-3 rounded-xl border border-line bg-surface p-5" data-testid="plan-change">
      <FormAlert state={state} />
      <input type="hidden" name="subscription" value={subscription} /><input type="hidden" name="plan_id" value={preview.plan.id} />
      <input type="hidden" name="expected_charge_minor" value={preview.charge_minor} /><input type="hidden" name="idempotency_key" value={key} />
      <p className="type-label text-ink">{up ? "Upgrade" : "Downgrade"} to {preview.plan.name}</p>
      <dl className="type-body-sm grid max-w-md grid-cols-2 gap-y-1">
        <dt className="text-ink-muted">Current price</dt><dd className="text-right tabular-nums">{m(preview.current_minor)}</dd>
        <dt className="text-ink-muted">New price</dt><dd className="text-right tabular-nums">{m(preview.new_minor)}</dd>
        <dt className="text-ink-muted">Rest of this period</dt><dd className="text-right tabular-nums">{(Number(preview.fraction) * 100).toFixed(1)}%</dd>
        {up ? <><dt className="type-label text-ink">Due now (prorated)</dt><dd className="type-label text-right tabular-nums text-ink">{m(preview.charge_minor)}</dd></> : null}
        {!up && preview.credit_minor ? <><dt className="type-label text-ink">Credit if changed now</dt><dd className="type-label text-right tabular-nums text-ink">{m(preview.credit_minor)}</dd></> : null}
      </dl>
      {up ? (
        <><input type="hidden" name="when" value="now" />
          <p className="type-body-sm text-ink-muted">We’ll raise an invoice for the prorated difference. The new plan applies as soon as it is paid; tax is added at checkout of the invoice.</p>
          <SubmitButton>Upgrade and pay {m(preview.charge_minor)}</SubmitButton></>
      ) : (
        <fieldset className="flex flex-col gap-2">
          <legend className="type-body-sm mb-1 text-ink">When should it change?</legend>
          {canSchedule ? <label className="type-body-sm flex items-center gap-2"><input type="radio" name="when" value="period_end" defaultChecked required />At the end of this period (no credit)</label> : null}
          <label className="type-body-sm flex items-center gap-2"><input type="radio" name="when" value="now" defaultChecked={!canSchedule} required />Now, with {m(preview.credit_minor)} credited to your balance</label>
          <SubmitButton variant="secondary" className="mt-2 self-start">Confirm downgrade</SubmitButton>
        </fieldset>
      )}
    </form>
  );
}

export function WithdrawSchedule({ subscription, schedule }: { subscription: string; schedule: string }) {
  const [state, action] = useAction(cancelScheduleAction);
  if (state.status === "ok") return <span className="type-body-sm text-success">{state.message}</span>;
  return (
    <form action={action}>
      <FormAlert state={state} />
      <input type="hidden" name="subscription" value={subscription} /><input type="hidden" name="schedule" value={schedule} />
      <SubmitButton variant="ghost" size="sm">Withdraw</SubmitButton>
    </form>
  );
}

export function BillingSettingsForm({ autoPay, email, canManage }: { autoPay: boolean; email: string | null; canManage: boolean }) {
  const [state, action] = useAction(billingSettingsAction);
  const [on, setOn] = React.useState(autoPay);
  return (
    <form action={action} className="flex max-w-lg flex-col gap-4">
      <FormAlert state={state} />
      <input type="hidden" name="auto_pay_from_wallet" value={on ? "1" : "0"} />
      <Checkbox checked={on} onChange={(e) => setOn(e.target.checked)} disabled={!canManage} label="Pay renewals and usage invoices from my account balance automatically" />
      <Field label="Billing email" hint="Invoices, receipts and payment reminders go here. Leave blank to send them to the owner and billing members." error={state.fieldErrors?.billing_email}>
        <Input name="billing_email" type="email" defaultValue={email ?? ""} disabled={!canManage} maxLength={191} />
      </Field>
      {canManage ? <SubmitButton className="self-start">Save</SubmitButton> : <p className="type-body-sm text-ink-muted">Only owners, admins and billing members can change these.</p>}
    </form>
  );
}

export function PlanPicker({ plans, currency, base }: { plans: { id: string; name: string; amount_minor: number; current: boolean }[]; currency: string; base: string }) {
  return (
    <form action={base} className="flex flex-wrap items-end gap-3">
      <Field label="Change plan">
        <Select name="plan" defaultValue="">
          <option value="" disabled>Choose a plan</option>
          {plans.map((p) => <option key={p.id} value={p.id} disabled={p.current}>{p.name} — {money(p.amount_minor, currency)}{p.current ? " (current)" : ""}</option>)}
        </Select>
      </Field>
      <Button type="submit" variant="secondary">See the price</Button>
    </form>
  );
}
