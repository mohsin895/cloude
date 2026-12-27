"use client";
import * as React from "react";
import Link from "next/link";
import { Alert, Button, Field, Icon, Input, Select, buttonVariants, formatMinor, type Currency } from "@nelsis/ui";
import type { Cart, CartItem, Country } from "@/lib/api/orders";
import { PERIOD_LABEL } from "@/lib/api/orders";
import { removeCartItemAction, updateCartAction, updateCartItemAction, type CartResult } from "@/app/(site)/cart/actions";
import { cartChanged } from "./CartLink";

/* The cart. Every change goes to Laravel, which re-prices the whole cart; nothing here computes a
   price. Items that can no longer be ordered (sold out, price removed) are flagged and block checkout. */

export function money(minor: number, currency: string) {
  return currency === "BDT" || currency === "USD" ? formatMinor(minor, currency as Currency) : `${currency} ${(minor / 100).toFixed(2)}`;
}

export function itemSubtitle(item: CartItem): string {
  if (item.kind !== "service") return `${item.years} ${item.years === 1 ? "year" : "years"}${item.kind === "domain_transfer" ? " · transfer" : item.kind === "domain_renew" ? " · renewal" : ""}`;
  return [item.cycle ? `Billed every ${PERIOD_LABEL[item.cycle] ?? item.cycle}` : null, item.location ? item.location.city : null, item.domain, item.quantity > 1 ? `× ${item.quantity}` : null].filter(Boolean).join(" · ");
}

export function CartView({ initial, countries, signedIn }: { initial: Cart; countries: Country[]; signedIn: boolean }) {
  const [cart, setCart] = React.useState(initial);
  const [error, setError] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);
  const [code, setCode] = React.useState(initial.coupon?.code ?? "");
  const cur = cart.currency;

  const run = async (p: Promise<CartResult>) => {
    setBusy(true);
    setError(null);
    const r = await p;
    setBusy(false);
    if (r.ok) { setCart(r.cart); cartChanged(); } else setError(r.issues?.[0] ?? r.message);
  };

  if (cart.count === 0) {
    return (
      <div className="mx-auto max-w-[760px] px-4 py-20 text-center">
        <Icon name="cart" size="xl" className="mx-auto mb-4 text-ink-subtle" />
        <h1 className="type-heading-lg mb-2 text-ink">Your cart is empty</h1>
        <p className="type-body-md mb-6 text-ink-muted">Find a plan or a domain to get started.</p>
        <div className="flex justify-center gap-3"><Link href="/pricing" className={buttonVariants()}>See plans</Link><Link href="/domains" className={buttonVariants({ variant: "secondary" })}>Search domains</Link></div>
      </div>
    );
  }

  return (
    <div className="mx-auto grid w-full max-w-[1200px] gap-8 px-4 py-10 md:px-8 lg:grid-cols-[1fr_360px]">
      <div className="flex flex-col gap-4">
        <h1 className="type-heading-xl text-ink">Your cart</h1>
        {error ? <Alert tone="danger" title="That didn’t work">{error}</Alert> : null}
        {cart.issues.length ? <Alert tone="warning" title="Some items need your attention">{cart.issues.join(" ")}</Alert> : null}
        <ul className="flex flex-col gap-3" aria-busy={busy}>
          {cart.items.map((item) => (
            <li key={item.id} className="rounded-xl border border-line bg-surface p-5" data-testid="cart-item">
              <div className="flex flex-wrap items-start gap-3">
                <div className="min-w-0 flex-1">
                  <p className="type-label text-ink">{item.kind === "service" ? item.title : item.domain}</p>
                  <p className="type-body-sm text-ink-muted">{item.kind === "service" ? itemSubtitle(item) : `${item.title} · ${itemSubtitle(item)}`}</p>
                </div>
                <p className="type-body-md font-semibold tabular-nums text-ink">{item.totals ? money(item.totals.due_today_minor, cur) : "—"}</p>
              </div>
              {item.lines.length > 1 ? (
                <ul className="type-body-sm mt-3 space-y-1 text-ink-muted">
                  {item.lines.map((l) => <li key={l.key} className="flex justify-between gap-3"><span>{l.label}{l.quantity > 1 ? ` × ${l.quantity}` : ""}</span><span className="tabular-nums">{money(l.recurring_minor + l.setup_minor, cur)}</span></li>)}
                </ul>
              ) : null}
              {item.discounts.map((d) => <p key={d.name} className="type-body-sm mt-1 flex justify-between text-success"><span>{d.name}</span><span className="tabular-nums">−{money(d.amount_minor, cur)}</span></p>)}
              {item.issues.map((i) => <p key={i.code} className="type-body-sm mt-2 text-danger">{i.message}</p>)}
              {item.warnings.filter((w) => !w.startsWith("Tax is calculated")).map((w) => <p key={w} className="type-body-sm mt-2 text-ink-muted">{w}</p>)}
              <div className="mt-3 flex flex-wrap items-center gap-3">
                {item.kind === "service" ? (
                  <>
                    {item.product && item.plan ? <Link href={`/order/${item.product.slug}/${item.plan.slug}`} className="type-body-sm text-primary hover:underline">Change plan</Link> : null}
                    <label className="type-body-sm flex items-center gap-2 text-ink-muted">Quantity
                      <Input type="number" size="sm" min={1} max={20} defaultValue={item.quantity} className="w-20"
                        onBlur={(e) => { const q = Number(e.target.value); if (q !== item.quantity && q >= 1) void run(updateCartItemAction(item.id, { quantity: q })); }} />
                    </label>
                  </>
                ) : (
                  <label className="type-body-sm flex items-center gap-2 text-ink-muted">Years
                    <Select size="sm" value={String(item.years)} onChange={(e) => void run(updateCartItemAction(item.id, { years: Number(e.target.value) }))}>
                      {[1, 2, 3, 5, 10].map((y) => <option key={y} value={y}>{y}</option>)}
                    </Select>
                  </label>
                )}
                <Button variant="ghost" size="sm" className="ml-auto" onClick={() => void run(removeCartItemAction(item.id))} aria-label={`Remove ${item.domain ?? item.title}`}>
                  <Icon name="trash" size="sm" /> Remove
                </Button>
              </div>
            </li>
          ))}
        </ul>
        <div className="flex flex-wrap gap-3"><Link href="/pricing" className="type-body-sm text-primary hover:underline">Add another service</Link><Link href="/domains" className="type-body-sm text-primary hover:underline">Add a domain</Link></div>
      </div>

      <aside className="h-fit rounded-xl border border-line bg-surface p-5 lg:sticky lg:top-24" aria-label="Order summary">
        <h2 className="type-heading-sm mb-4 text-ink">Summary</h2>
        <div className="mb-4 grid grid-cols-2 gap-3">
          <Field label="Currency">
            <Select value={cur} onChange={(e) => void run(updateCartAction({ currency: e.target.value }))}><option>BDT</option><option>USD</option></Select>
          </Field>
          <Field label="Country" hint="For tax">
            <Select value={cart.country ?? ""} onChange={(e) => void run(updateCartAction({ country: e.target.value || null }))}>
              <option value="">Choose…</option>
              {countries.map((c) => <option key={c.code} value={c.code}>{c.name}</option>)}
            </Select>
          </Field>
        </div>
        <form className="mb-4 flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); void run(updateCartAction({ coupon_code: code.trim() || null })); }}>
          <Field label="Promotion code" className="flex-1"><Input value={code} onChange={(e) => setCode(e.target.value)} maxLength={64} /></Field>
          <Button type="submit" variant="secondary" disabled={busy}>Apply</Button>
        </form>
        {cart.coupon ? (
          <p className={`type-body-sm mb-4 ${cart.coupon.applied ? "text-success" : "text-danger"}`} role="status">
            {cart.coupon.applied ? `${cart.coupon.code} applied.` : cart.coupon.message}
          </p>
        ) : null}
        <dl className="type-body-sm space-y-2 border-t border-line pt-4">
          {cart.totals.setup_minor ? <div className="flex justify-between"><dt className="text-ink-muted">Setup fees</dt><dd className="tabular-nums">{money(cart.totals.setup_minor, cur)}</dd></div> : null}
          {cart.totals.discount_minor ? <div className="flex justify-between text-success"><dt>Discounts</dt><dd className="tabular-nums">−{money(cart.totals.discount_minor, cur)}</dd></div> : null}
          <div className="flex justify-between"><dt className="text-ink-muted">{cart.totals.tax_inclusive ? "Tax included" : "Tax"}</dt><dd className="tabular-nums">{cart.country ? money(cart.totals.tax_minor, cur) : "At checkout"}</dd></div>
          <div className="flex justify-between border-t border-line pt-3"><dt className="type-label text-ink">Due today</dt><dd className="type-heading-sm tabular-nums text-ink" data-testid="cart-total">{money(cart.totals.due_today_minor, cur)}</dd></div>
          <div className="flex justify-between text-ink-muted"><dt>Renews at</dt><dd className="tabular-nums">{money(cart.totals.renewal_minor, cur)}</dd></div>
        </dl>
        {cart.checkout_ready ? (
          <Link href={signedIn ? "/checkout" : "/login?next=/checkout"} className={buttonVariants({ className: "mt-5 w-full" })}>{signedIn ? "Checkout" : "Sign in to check out"}</Link>
        ) : <Button className="mt-5 w-full" disabled>Checkout</Button>}
        {!signedIn ? <p className="type-body-sm mt-3 text-center text-ink-muted">New here? <Link href="/register?next=/checkout" className="text-primary hover:underline">Create an account</Link> — your cart is kept.</p> : null}
        <p className="type-caption mt-4 text-ink-subtle">Prices are checked again when you place the order.</p>
      </aside>
    </div>
  );
}
