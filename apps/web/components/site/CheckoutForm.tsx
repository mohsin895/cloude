"use client";
import * as React from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Alert, Badge, Button, Checkbox, Field, Input, Select } from "@nelsis/ui";
import { SubmitButton, useAction } from "@/components/auth/FormBits";
import type { CheckoutOptions } from "@/lib/api/orders";
import { placeOrderAction } from "@/lib/orders/actions";
import { itemSubtitle, money } from "./CartView";

/* Checkout: details → payment method → review and terms → place order. The total shown is sent
   back as expected_total_minor; if prices changed in the meantime Laravel refuses and the customer
   reviews the new total. The Idempotency-Key is created once per visit, so pressing the button twice
   (or a network retry) returns the same order. */

const METHOD_HINT: Record<string, string> = {
  sandbox: "Development only — opens a test payment page. No money moves.",
  bank_transfer: "You’ll see our bank details and a payment reference. Services start once the transfer is confirmed.",
  wallet: "Paid instantly from credit on your account.",
  sslcommerz: "You’ll be sent to SSLCommerz to pay by card, bKash, Nagad or internet banking.",
};

export function CheckoutForm({ options, orgName }: { options: CheckoutOptions; orgName: string }) {
  const router = useRouter();
  const [state, action] = useAction(placeOrderAction);
  const [idem] = React.useState(() => crypto.randomUUID().replace(/-/g, ""));
  const cart = options.cart;
  const cur = cart.currency;
  const total = cart.totals.due_today_minor;
  const methods = options.payment_methods;
  const [method, setMethod] = React.useState(methods[0]?.code ?? "");
  const [local, setLocal] = React.useState<Record<string, string>>({});
  const err = (k: string) => local[k] ?? state.fieldErrors?.[k];
  const priceChanged = state.data?.code === "checkout.price_changed";
  const addr = options.billing_address;
  const needsRegistrant = cart.items.some((i) => i.kind === "domain_register" || i.kind === "domain_transfer");

  return (
    <form action={action} onSubmit={(e) => {
      // A registry needs a reachable registrant. Catching it here keeps everything the customer has typed.
      if (!needsRegistrant) return;
      const f = new FormData(e.currentTarget);
      const miss: Record<string, string> = {};
      if (!String(f.get("contact_phone") ?? "").trim()) miss.contact_phone = "A phone number is required to register or transfer a domain.";
      if (!String(f.get("postal_code") ?? "").trim()) miss.postal_code = "A postcode is required to register or transfer a domain.";
      setLocal(miss);
      if (Object.keys(miss).length) e.preventDefault();
    }} className="mx-auto grid w-full max-w-[1200px] gap-8 px-4 py-10 md:px-8 lg:grid-cols-[1fr_380px]" noValidate>
      <input type="hidden" name="idempotency_key" value={idem} />
      <input type="hidden" name="expected_total_minor" value={total} />
      <div className="flex flex-col gap-8">
        <div>
          <p className="type-body-sm text-ink-muted"><Link href="/cart" className="hover:text-ink">Cart</Link> / Checkout</p>
          <h1 className="type-heading-xl text-ink">Checkout</h1>
          <p className="type-body-md text-ink-muted">Ordering for <strong className="text-ink">{orgName}</strong>.</p>
        </div>

        {state.status === "error" ? (
          <Alert tone={priceChanged ? "warning" : "danger"} title={priceChanged ? "The total has changed" : "We couldn’t place your order"}
            action={priceChanged ? <Button type="button" size="sm" variant="secondary" onClick={() => router.refresh()}>Review the new total</Button> : undefined}>
            {state.message}
            {state.data?.code === "checkout.email_unverified" ? <> <Link href="/account/profile" className="underline">Verify your email</Link>.</> : null}
          </Alert>
        ) : null}
        {!options.contact.email_verified ? <Alert tone="warning" title="Verify your email first">We need a verified email address before you place an order. Check your inbox or <Link href="/account/profile" className="underline">resend the link</Link>.</Alert> : null}

        <fieldset className="flex flex-col gap-4">
          <legend className="type-heading-sm mb-2 text-ink">Your details</legend>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Full name" required error={err("contact_name")}><Input name="contact_name" defaultValue={options.contact.name} autoComplete="name" required maxLength={120} /></Field>
            <Field label="Email for this order" required error={err("contact_email")}><Input name="contact_email" type="email" defaultValue={options.contact.email} autoComplete="email" required /></Field>
            <Field label="Phone" required={needsRegistrant} hint={needsRegistrant ? "Required by the domain registry. Include the country code, e.g. +8801711000000." : "Optional. For urgent questions about your order."} error={err("contact_phone")}><Input name="contact_phone" type="tel" defaultValue={options.contact.phone ?? ""} autoComplete="tel" required={needsRegistrant} /></Field>
          </div>
        </fieldset>

        <fieldset className="flex flex-col gap-4">
          <legend className="type-heading-sm mb-2 text-ink">Company <span className="type-body-sm font-normal text-ink-muted">(optional)</span></legend>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Company name" hint="Shown on the invoice." error={err("company_name")}><Input name="company_name" defaultValue={options.company.name ?? ""} autoComplete="organization" maxLength={200} /></Field>
            <Field label="Tax ID (BIN / VAT number)" error={err("company_tax_id")}><Input name="company_tax_id" defaultValue={options.company.tax_id ?? ""} maxLength={64} /></Field>
          </div>
        </fieldset>

        <fieldset className="flex flex-col gap-4">
          <legend className="type-heading-sm mb-2 text-ink">Billing address</legend>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Address" required error={err("line1")} className="sm:col-span-2"><Input name="line1" defaultValue={addr.line1 ?? ""} autoComplete="address-line1" required /></Field>
            <Field label="Address line 2" error={err("line2")} className="sm:col-span-2"><Input name="line2" defaultValue={addr.line2 ?? ""} autoComplete="address-line2" /></Field>
            <Field label="City" required error={err("city")}><Input name="city" defaultValue={addr.city ?? ""} autoComplete="address-level2" required /></Field>
            <Field label="State / division" error={err("region")}><Input name="region" defaultValue={addr.region ?? ""} autoComplete="address-level1" /></Field>
            <Field label="Postcode" required={needsRegistrant} hint={needsRegistrant ? "Required by the domain registry." : undefined} error={err("postal_code")}><Input name="postal_code" defaultValue={addr.postal_code ?? ""} autoComplete="postal-code" required={needsRegistrant} /></Field>
            <Field label="Country" required error={err("country")} hint="Sets the tax on your order.">
              <Select name="country" defaultValue={cart.country ?? addr.country ?? ""} required autoComplete="country"
                onChange={(e) => router.replace(`/checkout?country=${e.target.value}`, { scroll: false })}>
                <option value="">Choose…</option>
                {options.countries.map((c) => <option key={c.code} value={c.code}>{c.name}</option>)}
              </Select>
            </Field>
          </div>
          <Checkbox name="save_address" value="1" label="Save as my organisation’s billing address" defaultChecked={!addr.line1} />
        </fieldset>

        {total > 0 ? (
          <fieldset className="flex flex-col gap-3" aria-describedby="pay-hint">
            <legend className="type-heading-sm mb-2 text-ink">Payment method</legend>
            {methods.length === 0 ? <Alert tone="warning" title="No payment method available">There is no payment method for {cur} right now. Switch currency in your cart or contact sales.</Alert> : null}
            {methods.map((m) => {
              const short = m.driver === "wallet" && (m.balance_minor ?? 0) < total;
              return (
                <label key={m.code} className={`flex cursor-pointer gap-3 rounded-xl border p-4 ${method === m.code ? "border-primary bg-primary-soft/30" : "border-line bg-surface"} ${short ? "opacity-60" : ""}`}>
                  <input type="radio" name="payment_method" value={m.code} checked={method === m.code} onChange={() => setMethod(m.code)} disabled={short} className="mt-1" />
                  <span className="flex-1">
                    <span className="type-label flex items-center gap-2 text-ink">{m.name}{m.test_mode ? <Badge tone="warning">Test</Badge> : null}</span>
                    <span className="type-body-sm block text-ink-muted">{m.driver === "wallet" ? `Balance ${money(m.balance_minor ?? 0, cur)}. ` : ""}{short ? "Not enough credit for this order." : METHOD_HINT[m.driver] ?? m.description}</span>
                  </span>
                </label>
              );
            })}
            {err("payment_method") ? <p className="type-body-sm text-danger">{err("payment_method")}</p> : null}
            <p id="pay-hint" className="type-body-sm text-ink-muted">Your services are set up after the payment is confirmed. Unpaid orders are cancelled after the payment window.</p>
          </fieldset>
        ) : null}
      </div>

      <aside className="h-fit rounded-xl border border-line bg-surface p-5 lg:sticky lg:top-24" aria-label="Order review">
        <h2 className="type-heading-sm mb-4 text-ink">Review your order</h2>
        <ul className="mb-4 flex flex-col gap-3">
          {cart.items.map((i) => (
            <li key={i.id} className="flex justify-between gap-3">
              <span className="min-w-0"><span className="type-label block text-ink">{i.kind === "service" ? i.title : i.domain}</span><span className="type-caption text-ink-muted">{itemSubtitle(i)}</span></span>
              <span className="type-body-sm tabular-nums text-ink">{i.totals ? money(i.totals.due_today_minor, cur) : "—"}</span>
            </li>
          ))}
        </ul>
        <dl className="type-body-sm space-y-2 border-t border-line pt-4">
          {cart.totals.discount_minor ? <div className="flex justify-between text-success"><dt>Discounts{cart.coupon?.applied ? ` (${cart.coupon.code})` : ""}</dt><dd className="tabular-nums">−{money(cart.totals.discount_minor, cur)}</dd></div> : null}
          <div className="flex justify-between"><dt className="text-ink-muted">{cart.totals.tax_inclusive ? "Tax included" : "Tax"}</dt><dd className="tabular-nums">{money(cart.totals.tax_minor, cur)}</dd></div>
          <div className="flex justify-between border-t border-line pt-3"><dt className="type-label text-ink">Total due today</dt><dd className="type-heading-sm tabular-nums text-ink" data-testid="checkout-total">{money(total, cur)}</dd></div>
          <div className="flex justify-between text-ink-muted"><dt>Then renews at</dt><dd className="tabular-nums">{money(cart.totals.renewal_minor, cur)}</dd></div>
        </dl>
        {cart.issues.length ? <Alert tone="warning" title="Fix your cart first" className="mt-4">{cart.issues.join(" ")} <Link href="/cart" className="underline">Open cart</Link></Alert> : null}
        <div className="mt-5 flex flex-col gap-4">
          <Checkbox name="accept_terms" value="1" required
            label="I agree to the Terms of Service"
            description={`Version ${options.terms.version}. Read the terms and the refund policy before you order.`} />
          <p className="type-caption -mt-2 flex gap-3"><a href={options.terms.url} target="_blank" rel="noreferrer" className="text-primary underline">Terms of Service</a><a href={options.terms.refund_policy_url} target="_blank" rel="noreferrer" className="text-primary underline">Refund policy</a></p>
          {err("accept_terms") ? <p className="type-body-sm -mt-2 text-danger">{err("accept_terms")}</p> : null}
          <SubmitButton disabled={!cart.checkout_ready || (total > 0 && !method)} pendingLabel="Placing your order…">{total > 0 ? `Place order and pay ${money(total, cur)}` : "Place order"}</SubmitButton>
        </div>
      </aside>
    </form>
  );
}
