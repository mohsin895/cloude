"use client";
import * as React from "react";
import Link from "next/link";
import { Badge, Button, Checkbox, Field, Input, Select, Textarea, formatMinor, type Currency } from "@nelsis/ui";
import type { ProductDetail, ProductPlan, Quote } from "@/lib/api/catalog";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { requestQuoteAction } from "@/app/(site)/order/actions";
import { ServerDetails, type ComputeChoice } from "@/components/compute/ServerDetails";
import { addToCartAction, updateCartAction } from "@/app/(site)/cart/actions";
import { useRouter } from "next/navigation";
import { cartChanged } from "./CartLink";
import { useCurrency } from "./CurrencyProvider";

/* Configuration wizard: plan → location & billing → options & add-ons → review. Every change is
   re-priced by the pricing engine (POST /api/pricing/quote → Laravel), so the summary always shows
   the database's numbers: lines, discounts, tax, amount due today and renewal. */

type State = {
  plan: string; location: string; cycle: string; currency: string; quantity: number; country: string; promo: string;
  options: Record<string, string | number | boolean>; addons: Record<string, number>;
};

const STEPS = ["Plan", "Location & billing", "Customise", "Review"] as const;
const PERIOD: Record<string, string> = { hourly: "hour", monthly: "month", quarterly: "quarter", semiannual: "6 months", annual: "year", biennial: "2 years", triennial: "3 years" };
const LOC_TONE = { available: "success", limited: "warning", sold_out: "danger", coming_soon: "neutral" } as const;
const LOC_LABEL = { available: "Available", limited: "Limited", sold_out: "Sold out", coming_soon: "Coming soon" } as const;

function money(minor: number, currency: string) {
  return currency === "BDT" || currency === "USD" ? formatMinor(minor, currency as Currency) : `${currency} ${(minor / 100).toFixed(2)}`;
}

function defaults(detail: ProductDetail, plan: ProductPlan, currency: string, init: Record<string, string | undefined>): State {
  const priced = plan.prices.filter((p) => p.currency === currency).map((p) => p.cycle);
  const cycle = init.cycle && priced.includes(init.cycle) ? init.cycle : priced.includes("monthly") ? "monthly" : priced[0] ?? detail.cycles[0]?.code ?? "monthly";
  const firstLoc = plan.locations.find((l) => l.status === "available" || l.status === "limited")?.code ?? "";
  const options: State["options"] = {};
  for (const o of detail.options) {
    if (o.plan_ids && !o.plan_ids.includes(plan.id)) continue;
    const q = init[`o_${o.key}`];
    if (o.type === "select") options[o.key] = q ?? o.values.find((v) => v.is_default)?.value ?? (o.required ? o.values[0]?.value ?? "" : "");
    else if (o.type === "quantity") options[o.key] = q !== undefined ? Number(q) : o.min_quantity ?? 0;
    else options[o.key] = q === "1";
  }
  const addons: State["addons"] = {};
  for (const a of detail.addons) if (init[`a_${a.slug}`]) addons[a.slug] = Math.max(1, Number(init[`a_${a.slug}`]) || 1);
  return {
    plan: plan.slug, cycle, currency, options, addons,
    location: init.location && plan.locations.some((l) => l.code === init.location) ? init.location : firstLoc,
    quantity: Math.max(1, Math.min(20, Number(init.quantity) || 1)), country: init.country ?? (currency === "BDT" ? "BD" : ""), promo: init.promo ?? "",
  };
}

export function ConfigWizard({ detail, initialPlan, initial }: { detail: ProductDetail; initialPlan: string; initial: Record<string, string | undefined> }) {
  const { currency: siteCurrency } = useCurrency();
  const startPlan = detail.plans.find((p) => p.slug === initialPlan) ?? detail.plans[0]!;
  const [s, setS] = React.useState<State>(() => defaults(detail, startPlan, initial.currency ?? "BDT", initial));
  const [step, setStep] = React.useState(0);
  const [quote, setQuote] = React.useState<Quote | null>(null);
  const [loading, setLoading] = React.useState(false);
  const [failed, setFailed] = React.useState(false);
  const [promoInput, setPromoInput] = React.useState(s.promo);
  const plan = detail.plans.find((p) => p.slug === s.plan) ?? startPlan;
  const quoteOnly = detail.product.quote_only || plan.availability === "quote";
  const cyclesForPlan = detail.cycles.filter((c) => plan.prices.some((p) => p.cycle === c.code && p.currency === s.currency));
  const otherCurrency = s.currency === "BDT" ? "USD" : "BDT";

  // Follow the site's currency switch unless the link fixed one.
  React.useEffect(() => {
    if (!initial.currency && siteCurrency !== s.currency) setS((x) => ({ ...defaults(detail, plan, siteCurrency, { ...serialise(x) }), currency: siteCurrency }));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [siteCurrency]);

  // Re-price on every change (debounced), and keep the URL shareable.
  React.useEffect(() => {
    if (quoteOnly) return;
    const ctrl = new AbortController();
    const t = setTimeout(async () => {
      setLoading(true);
      setFailed(false);
      try {
        const res = await fetch("/api/pricing/quote", {
          method: "POST", headers: { "Content-Type": "application/json" }, signal: ctrl.signal,
          body: JSON.stringify({
            product: detail.product.slug, plan: s.plan, cycle: s.cycle, currency: s.currency, location: s.location || undefined, quantity: s.quantity,
            country: s.country || undefined, promo_code: s.promo || undefined, options: s.options,
            addons: Object.entries(s.addons).filter(([, n]) => n > 0).map(([slug, quantity]) => ({ slug, quantity })),
          }),
        });
        if (!res.ok) throw new Error(String(res.status));
        setQuote(((await res.json()) as { data: Quote }).data);
      } catch (e) {
        if ((e as Error).name !== "AbortError") setFailed(true);
      } finally {
        if (!ctrl.signal.aborted) setLoading(false);
      }
    }, 250);
    const url = `${window.location.pathname.replace(/[^/]+$/, s.plan)}?${new URLSearchParams(serialise(s))}`;
    window.history.replaceState(null, "", url);
    return () => { clearTimeout(t); ctrl.abort(); };
  }, [s, detail.product.slug, quoteOnly]);

  const set = (patch: Partial<State>) => setS((x) => ({ ...x, ...patch }));
  const choosePlan = (p: ProductPlan) => setS((x) => ({ ...defaults(detail, p, x.currency, { ...serialise(x), location: x.location }), country: x.country, promo: x.promo, quantity: x.quantity }));
  const optionPrice = (prices: { cycle: string; currency: string; amount_minor: number }[]) => prices.find((p) => p.cycle === s.cycle && p.currency === s.currency);
  const cycleLabel = detail.cycles.find((c) => c.code === s.cycle)?.label ?? s.cycle;
  const period = PERIOD[s.cycle] ?? cycleLabel.toLowerCase();
  const showLocation = detail.product.requires_location || plan.locations.length > 0;
  const options = detail.options.filter((o) => !o.plan_ids || o.plan_ids.includes(plan.id));

  return (
    <div className="mx-auto w-full max-w-[1200px] px-4 pb-32 pt-10 md:px-8 lg:pb-16">
      <nav aria-label="Breadcrumb" className="type-body-sm mb-2 text-ink-muted"><Link href="/pricing" className="hover:text-ink">Pricing</Link> / {detail.product.name}</nav>
      <h1 className="type-heading-xl mb-2 text-ink">Configure {detail.product.name}</h1>
      <p className="type-body-lg mb-8 max-w-2xl text-ink-muted">{detail.product.summary}</p>

      {quoteOnly ? (
        <QuoteRequest detail={detail} plan={plan} currency={s.currency} summary={`${detail.product.name} — ${plan.name}`} />
      ) : (
        <div className="grid gap-8 lg:grid-cols-[1fr_380px]">
          <div>
            <ol className="mb-8 flex flex-wrap gap-2" aria-label="Steps">
              {STEPS.map((label, i) => (
                <li key={label}>
                  <button type="button" onClick={() => setStep(i)} aria-current={i === step ? "step" : undefined}
                    className="type-label inline-flex items-center gap-2 rounded-full border border-line px-3 py-1.5 text-ink-muted aria-[current=step]:border-primary aria-[current=step]:bg-primary-soft aria-[current=step]:text-primary-soft-ink">
                    <span className="inline-flex size-5 items-center justify-center rounded-full bg-surface-sunken text-[11px] tabular-nums">{i + 1}</span>{label}
                  </button>
                </li>
              ))}
            </ol>

            {step === 0 ? (
              <fieldset>
                <legend className="type-heading-md mb-4 text-ink">Choose a plan</legend>
                <div className="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Plan">
                  {detail.plans.map((p) => {
                    const price = p.prices.find((x) => x.cycle === s.cycle && x.currency === s.currency) ?? p.prices.find((x) => x.currency === s.currency);
                    const selected = p.slug === s.plan;
                    return (
                      <button key={p.id} type="button" role="radio" aria-checked={selected} onClick={() => choosePlan(p)} disabled={p.availability === "sold_out"}
                        className="rounded-xl border border-line bg-surface p-4 text-left transition hover:border-line-strong disabled:opacity-50 aria-checked:border-primary aria-checked:ring-2 aria-checked:ring-primary/20">
                        <div className="mb-2 flex items-center justify-between gap-2">
                          <span className="type-heading-sm text-ink">{p.name}</span>
                          {p.availability === "limited" ? <Badge tone="warning">Limited</Badge> : p.availability === "sold_out" ? <Badge tone="danger">Sold out</Badge> : p.featured ? <Badge tone="primary">Popular</Badge> : null}
                        </div>
                        <ul className="type-body-sm mb-3 flex flex-wrap gap-x-3 gap-y-1 text-ink-muted">
                          {p.attributes.filter((a) => a.highlight).slice(0, 4).map((a) => <li key={a.key}><span className="text-ink">{a.value}</span> <span>{a.data_type === "integer" || a.data_type === "decimal" ? a.label.replace(/^NVMe /, "") : ""}</span></li>)}
                        </ul>
                        {price ? <p className="type-label text-ink">{money(price.amount_minor, price.currency)} <span className="text-ink-muted">/ {detail.cycles.find((c) => c.code === price.cycle)?.label.toLowerCase()}</span></p> : <p className="type-body-sm text-ink-muted">Not sold in {s.currency}</p>}
                      </button>
                    );
                  })}
                </div>
                {plan.attributes.length ? (
                  <details className="mt-6 rounded-lg border border-line bg-surface p-4">
                    <summary className="type-label cursor-pointer text-ink">Everything in {plan.name}</summary>
                    <dl className="type-body-sm mt-3 grid gap-2 sm:grid-cols-2">{plan.attributes.map((a) => <div key={a.key} className="flex justify-between gap-3 border-b border-line py-1"><dt className="text-ink-muted">{a.label}</dt><dd className="text-right text-ink">{a.value}</dd></div>)}</dl>
                  </details>
                ) : null}
                {detail.plans.length > 1 ? <p className="type-body-sm mt-4"><Link className="text-primary hover:underline" href={`/compare/plans?plans=${detail.plans.slice(0, 4).map((p) => p.id).join(",")}&currency=${s.currency}`}>Compare these plans side by side</Link></p> : null}
              </fieldset>
            ) : null}

            {step === 1 ? (
              <div className="flex flex-col gap-8">
                {showLocation ? (
                  <fieldset>
                    <legend className="type-heading-md mb-4 text-ink">Data-centre location</legend>
                    {plan.locations.length ? (
                      <div className="grid gap-3 sm:grid-cols-3" role="radiogroup" aria-label="Location">
                        {plan.locations.map((l) => {
                          const orderable = l.status === "available" || l.status === "limited";
                          return (
                            <button key={l.code} type="button" role="radio" aria-checked={s.location === l.code} disabled={!orderable} onClick={() => set({ location: l.code })}
                              className="rounded-lg border border-line bg-surface p-3 text-left hover:border-line-strong disabled:cursor-not-allowed disabled:opacity-60 aria-checked:border-primary aria-checked:ring-2 aria-checked:ring-primary/20">
                              <span className="type-label block text-ink">{l.city}</span>
                              <span className="type-body-sm mb-2 block text-ink-muted">{l.country_code}</span>
                              <Badge tone={LOC_TONE[l.status]} dot>{LOC_LABEL[l.status]}</Badge>
                              {l.status === "limited" && l.free_instances !== null ? <span className="type-body-sm mt-1 block text-ink-muted">{l.free_instances} left</span> : null}
                            </button>
                          );
                        })}
                      </div>
                    ) : <p className="type-body-md text-ink-muted">This plan has no location open for orders right now.</p>}
                    <p className="type-body-sm mt-3 text-ink-muted">Availability reflects capacity our team has recorded. Where capacity is not tracked, we confirm it before provisioning.</p>
                  </fieldset>
                ) : null}
                <fieldset>
                  <legend className="type-heading-md mb-4 text-ink">Billing period</legend>
                  {cyclesForPlan.length ? (
                    <div className="grid gap-3 sm:grid-cols-3" role="radiogroup" aria-label="Billing period">
                      {cyclesForPlan.map((c) => {
                        const p = plan.prices.find((x) => x.cycle === c.code && x.currency === s.currency)!;
                        const promo = detail.promotions.find((x) => x.cycles?.includes(c.code));
                        return (
                          <button key={c.code} type="button" role="radio" aria-checked={s.cycle === c.code} onClick={() => set({ cycle: c.code })}
                            className="rounded-lg border border-line bg-surface p-3 text-left hover:border-line-strong aria-checked:border-primary aria-checked:ring-2 aria-checked:ring-primary/20">
                            <span className="type-label block text-ink">{c.label}</span>
                            <span className="type-body-md block text-ink">{money(p.amount_minor, s.currency)}{p.regular_amount_minor ? <s className="type-body-sm ml-2 text-ink-subtle">{money(p.regular_amount_minor, s.currency)}</s> : null}</span>
                            {c.months > 1 ? <span className="type-body-sm block text-ink-muted">{money(Math.round(p.amount_minor / c.months), s.currency)} / month</span> : null}
                            {p.setup_fee_minor ? <span className="type-body-sm block text-ink-muted">+ {money(p.setup_fee_minor, s.currency)} setup</span> : null}
                            {promo ? <Badge tone="primary" className="mt-2">{promo.type === "percent" ? `${promo.value}% off` : "Offer"}</Badge> : null}
                          </button>
                        );
                      })}
                    </div>
                  ) : (
                    <p className="type-body-md text-ink-muted">This plan isn’t sold in {s.currency}. <button type="button" className="text-primary underline" onClick={() => setS((x) => defaults(detail, plan, otherCurrency, serialise(x)))}>Show {otherCurrency} prices</button></p>
                  )}
                </fieldset>
              </div>
            ) : null}

            {step === 2 ? (
              <div className="flex flex-col gap-8">
                {options.length ? (
                  <fieldset className="flex flex-col gap-5">
                    <legend className="type-heading-md mb-1 text-ink">Options</legend>
                    {options.map((o) => (
                      <div key={o.key}>
                        {o.type === "select" ? (
                          <Field label={o.label} hint={o.description ?? undefined} required={o.required}>
                            <Select value={String(s.options[o.key] ?? "")} onChange={(e) => set({ options: { ...s.options, [o.key]: e.target.value } })}>
                              {!o.required ? <option value="">None</option> : null}
                              {o.values.map((v) => {
                                const p = optionPrice(v.prices);
                                return <option key={v.value} value={v.value} disabled={!v.included && !p}>{v.label}{v.included ? "" : p ? ` (+${money(p.amount_minor, s.currency)})` : " (not available for this billing period)"}</option>;
                              })}
                            </Select>
                          </Field>
                        ) : o.type === "quantity" ? (
                          <Field label={`${o.label}${o.unit ? ` (${o.unit})` : ""}`} hint={[o.description, (() => { const p = optionPrice(o.values[0]?.prices ?? []); return p ? `${money(p.amount_minor, s.currency)} each per ${period}` : null; })()].filter(Boolean).join(" · ")}>
                            <Input type="number" min={o.min_quantity ?? 0} max={o.max_quantity ?? undefined} step={o.step} value={Number(s.options[o.key] ?? 0)} onChange={(e) => set({ options: { ...s.options, [o.key]: Number(e.target.value) } })} />
                          </Field>
                        ) : (
                          <Checkbox label={`${o.label}${(() => { const p = optionPrice(o.values[0]?.prices ?? []); return p ? ` (+${money(p.amount_minor, s.currency)})` : ""; })()}`} description={o.description ?? undefined}
                            checked={Boolean(s.options[o.key])} onChange={(e) => set({ options: { ...s.options, [o.key]: e.currentTarget.checked } })} />
                        )}
                      </div>
                    ))}
                  </fieldset>
                ) : null}
                {detail.addons.length ? (
                  <fieldset className="flex flex-col gap-3">
                    <legend className="type-heading-md mb-1 text-ink">Add-ons</legend>
                    {detail.addons.map((a) => {
                      const p = a.billing === "one_time" ? a.prices.find((x) => x.cycle === null && x.currency === s.currency) : a.prices.find((x) => x.cycle === s.cycle && x.currency === s.currency);
                      return (
                        <Checkbox key={a.slug} disabled={!p} checked={Boolean(s.addons[a.slug])} onChange={(e) => set({ addons: { ...s.addons, [a.slug]: e.currentTarget.checked ? 1 : 0 } })}
                          label={`${a.name}${p ? ` (+${money(p.amount_minor, s.currency)}${a.billing === "one_time" ? " once" : ""})` : " (not available for this billing period)"}`} description={a.description ?? undefined} />
                      );
                    })}
                  </fieldset>
                ) : null}
                {!options.length && !detail.addons.length ? <p className="type-body-md text-ink-muted">This plan has no extra options. Continue to review.</p> : null}
              </div>
            ) : null}

            {step === 3 ? (
              <div className="flex flex-col gap-6">
                <h2 className="type-heading-md text-ink">Review</h2>
                <div className="grid gap-4 sm:grid-cols-2">
                  <Field label="Billing country" hint="Used for tax and regional prices.">
                    <Select value={s.country} onChange={(e) => set({ country: e.target.value })}>
                      <option value="">Not listed / decide at checkout</option>
                      {detail.countries.map((c) => <option key={c.code} value={c.code}>{c.name}</option>)}
                    </Select>
                  </Field>
                  {detail.attributes.length && detail.product.requires_location ? (
                    <Field label="Quantity" hint="Identical servers with this configuration.">
                      <Input type="number" min={1} max={20} value={s.quantity} onChange={(e) => set({ quantity: Math.max(1, Math.min(20, Number(e.target.value) || 1)) })} />
                    </Field>
                  ) : null}
                </div>
                <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); set({ promo: promoInput.trim() }); }}>
                  <Field label="Promotion code" className="flex-1"><Input value={promoInput} onChange={(e) => setPromoInput(e.target.value)} maxLength={40} /></Field>
                  <Button type="submit" variant="secondary">Apply</Button>
                  {s.promo ? <Button type="button" variant="ghost" onClick={() => { setPromoInput(""); set({ promo: "" }); }}>Remove</Button> : null}
                </form>
                <AddToCart detail={detail} plan={plan} s={s} quote={quote} />
                <details className="rounded-xl border border-line bg-surface-sunken p-5">
                  <summary className="type-label cursor-pointer text-ink">Prefer to talk to our team first?</summary>
                  <p className="type-body-sm mb-4 mt-2 text-ink-muted">Send this configuration to sales and we’ll confirm availability and reply, at the price shown.</p>
                  <QuoteRequest detail={detail} plan={plan} currency={s.currency} configuration={{ ...serialise(s), quote_total_minor: quote?.totals?.due_today_minor }} summary={summaryText(detail, s, quote)} compact />
                </details>
              </div>
            ) : null}

            <div className="mt-10 flex justify-between gap-3">
              <Button variant="ghost" disabled={step === 0} onClick={() => setStep((x) => Math.max(0, x - 1))}>Back</Button>
              {step < STEPS.length - 1 ? <Button onClick={() => setStep((x) => Math.min(STEPS.length - 1, x + 1))}>Continue</Button> : null}
            </div>
          </div>

          <Summary quote={quote} loading={loading} failed={failed} currency={s.currency} period={period} onReview={() => setStep(3)} />
        </div>
      )}
    </div>
  );
}

function AddToCart({ detail, plan, s, quote }: { detail: ProductDetail; plan: ProductPlan; s: State; quote: Quote | null }) {
  const router = useRouter();
  const [domain, setDomain] = React.useState("");
  const [registerDomain, setRegisterDomain] = React.useState(false);
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [isServer, setIsServer] = React.useState(false);
  const [compute, setCompute] = React.useState<ComputeChoice>({ hostname: "", os_template_id: "", ssh_key_ids: [] });
  const needsDomain = detail.product.requires_domain;

  const add = async () => {
    setError(null);
    if (isServer && s.quantity !== 1) { setError("Order servers one at a time, so each gets its own name and keys. Set the quantity to 1 in the review step."); return; }
    setBusy(true);
    const d = domain.trim().toLowerCase();
    const r = await addToCartAction({
      kind: "service", plan_id: plan.id, cycle: s.cycle, quantity: s.quantity, currency: s.currency, domain: needsDomain ? d : null,
      config: { location: s.location || null, options: s.options, addons: Object.entries(s.addons).filter(([, n]) => n > 0).map(([slug, quantity]) => ({ slug, quantity })), ...(isServer ? { compute } : {}) },
    });
    let partial = false;
    if (r.ok && needsDomain && registerDomain && d) {
      const dr = await addToCartAction({ kind: "domain_register", domain: d, years: 1 });
      if (!dr.ok) { partial = true; setError(`The plan is in your cart, but the domain could not be added: ${dr.issues?.[0] ?? dr.message}`); }
    }
    if (r.ok && (s.country || s.promo)) await updateCartAction({ ...(s.country ? { country: s.country } : {}), ...(s.promo ? { coupon_code: s.promo } : {}) });
    setBusy(false);
    if (!r.ok) { setError(r.issues?.[0] ?? r.message); return; }
    cartChanged();
    if (!partial) router.push("/cart");
  };

  return (
    <div className="rounded-xl border border-primary/30 bg-primary-soft/30 p-5">
      <p className="type-label mb-3 text-ink">Ready to order?</p>
      <ServerDetails planId={plan.id} value={compute} onChange={setCompute} onKind={setIsServer} />
      {needsDomain ? (
        <div className="mb-4 flex flex-col gap-3">
          <Field label="Domain for this service" hint="The website or mail domain this plan is for, e.g. yourbrand.com.">
            <Input value={domain} onChange={(e) => setDomain(e.target.value)} placeholder="yourbrand.com" maxLength={253} autoComplete="off" spellCheck={false} />
          </Field>
          <Checkbox checked={registerDomain} onChange={(e) => setRegisterDomain(e.target.checked)} label="I need to register this domain" description="Adds a one-year registration to your cart. Availability is confirmed with the registry after payment." />
        </div>
      ) : null}
      {error ? <p className="type-body-sm mb-3 text-danger" role="alert">{error}</p> : null}
      <Button onClick={() => void add()} loading={busy} disabled={!quote?.orderable || (needsDomain && !domain.trim())}>Add to cart</Button>
      {!quote?.orderable && quote?.issues?.length ? <p className="type-body-sm mt-2 text-ink-muted">{quote.issues[0]?.message}</p> : null}
    </div>
  );
}

function serialise(s: State): Record<string, string> {
  const out: Record<string, string> = { cycle: s.cycle, currency: s.currency };
  if (s.location) out.location = s.location;
  if (s.quantity > 1) out.quantity = String(s.quantity);
  if (s.country) out.country = s.country;
  if (s.promo) out.promo = s.promo;
  for (const [k, v] of Object.entries(s.options)) if (v !== "" && v !== false && v !== 0) out[`o_${k}`] = v === true ? "1" : String(v);
  for (const [k, n] of Object.entries(s.addons)) if (n > 0) out[`a_${k}`] = String(n);
  return out;
}

function summaryText(detail: ProductDetail, s: State, q: Quote | null): string {
  const lines = (q?.lines ?? []).map((l) => `- ${l.label}`);
  return [`${detail.product.name} — ${detail.plans.find((p) => p.slug === s.plan)?.name}`, `Billing: ${detail.cycles.find((c) => c.code === s.cycle)?.label} in ${s.currency}`,
    s.location ? `Location: ${s.location.toUpperCase()}` : null, s.quantity > 1 ? `Quantity: ${s.quantity}` : null, ...lines,
    q?.totals ? `Quoted total due today: ${money(q.totals.due_today_minor, s.currency)}` : null].filter(Boolean).join("\n");
}

function Summary({ quote, loading, failed, currency, period, onReview }: { quote: Quote | null; loading: boolean; failed: boolean; currency: string; period: string; onReview: () => void }) {
  const t = quote?.totals;
  const per = quote?.billing_unit === "hour" ? "hour" : period;
  return (
    <>
      <aside aria-label="Price summary" aria-busy={loading} className="h-fit rounded-xl border border-line bg-surface p-5 lg:sticky lg:top-24">
        <div className="mb-3 flex items-center justify-between"><h2 className="type-heading-sm text-ink">Summary</h2>{loading ? <span className="type-body-sm text-ink-muted">Updating…</span> : null}</div>
        {failed ? <p role="alert" className="type-body-sm text-danger">Prices couldn’t be loaded. Check your connection and try again.</p> : null}
        {quote ? (
          <>
            <ul className="type-body-sm divide-y divide-line" data-testid="quote-lines">
              {quote.lines.map((l) => (
                <li key={l.kind + l.key} className="flex justify-between gap-3 py-2">
                  <span className="text-ink">{l.label}{l.note && l.note !== "Included" ? <span className="block text-ink-muted">{l.note}</span> : null}</span>
                  <span className="whitespace-nowrap text-right tabular-nums text-ink">
                    {l.recurring_minor ? money(l.recurring_minor, currency) : l.setup_minor ? "" : "Included"}
                    {l.regular_minor ? <s className="block text-ink-subtle">{money(l.regular_minor, currency)}</s> : null}
                    {l.setup_minor ? <span className="block text-ink-muted">{money(l.setup_minor, currency)} {l.recurring_minor ? "setup" : "once"}</span> : null}
                  </span>
                </li>
              ))}
              {quote.discounts.map((d) => (
                <li key={d.id} className="flex justify-between gap-3 py-2 text-success">
                  <span>{d.name}{d.code ? ` (${d.code})` : ""}<span className="block text-ink-muted">{d.duration === "first_cycle" ? "First payment" : d.duration === "forever" ? "Every renewal" : `${d.cycles} billing periods`}</span></span>
                  <span className="whitespace-nowrap tabular-nums">−{money(d.amount_minor, currency)}</span>
                </li>
              ))}
              {quote.taxes.map((x) => (
                <li key={x.name} className="flex justify-between gap-3 py-2 text-ink-muted"><span>{x.name} {x.rate_percent}%{x.inclusive ? " (included)" : ""}</span><span className="tabular-nums">{money(x.amount_minor, currency)}</span></li>
              ))}
            </ul>
            {t ? (
              <dl className="mt-3 border-t border-line pt-3">
                <div className="flex justify-between"><dt className="type-label text-ink">Due today</dt><dd className="type-heading-md tabular-nums text-ink" data-testid="due-today">{money(t.due_today_minor, currency)}</dd></div>
                <div className="type-body-sm mt-1 flex justify-between text-ink-muted"><dt>Then</dt><dd className="tabular-nums">{money(t.renewal_minor, currency)} / {per}</dd></div>
                {t.monthly_equivalent_minor !== null && quote.months && quote.months > 1 ? <div className="type-body-sm flex justify-between text-ink-muted"><dt>Monthly equivalent</dt><dd className="tabular-nums">{money(t.monthly_equivalent_minor, currency)}</dd></div> : null}
              </dl>
            ) : null}
            {quote.issues.length ? (
              <ul role="alert" className="mt-4 flex flex-col gap-1">{quote.issues.map((i) => <li key={i.code + i.message} className="type-body-sm rounded-md bg-danger/10 px-3 py-2 text-ink">{i.message}</li>)}</ul>
            ) : null}
            {quote.warnings.length ? <ul className="type-body-sm mt-3 flex flex-col gap-1 text-ink-muted">{quote.warnings.map((w) => <li key={w}>{w}</li>)}</ul> : null}
            {quote.contract_price ? <p className="type-body-sm mt-3 text-ink-muted">Your organisation’s contract price applies.</p> : null}
          </>
        ) : !failed ? <p className="type-body-sm text-ink-muted">Calculating…</p> : null}
      </aside>
      {t ? (
        <div className="fixed inset-x-0 bottom-0 z-[var(--z-sticky)] flex items-center justify-between gap-3 border-t border-line bg-surface/95 px-4 py-3 backdrop-blur lg:hidden">
          <div><p className="type-body-sm text-ink-muted">Due today</p><p className="type-heading-sm tabular-nums text-ink">{money(t.due_today_minor, currency)}</p></div>
          <Button onClick={onReview}>Review</Button>
        </div>
      ) : null}
    </>
  );
}

function QuoteRequest({ detail, plan, currency, configuration, summary, compact }: { detail: ProductDetail; plan: ProductPlan; currency: string; configuration?: Record<string, unknown>; summary: string; compact?: boolean }) {
  const [state, action] = useAction(requestQuoteAction);
  if (state.status === "ok") return <FormAlert state={state} />;
  const err = (k: string) => state.fieldErrors?.[k];
  return (
    <form action={action} className={`flex flex-col gap-4 ${compact ? "" : "max-w-2xl rounded-xl border border-line bg-surface p-6"}`}>
      {!compact ? <><h2 className="type-heading-md text-ink">Request a quote for {plan.name}</h2><p className="type-body-md text-ink-muted">This plan is priced for your requirements. Tell us what you need and our team will reply with a price.</p></> : null}
      <input type="hidden" name="product" value={detail.product.slug} />
      <input type="hidden" name="plan" value={plan.slug} />
      <input type="hidden" name="currency" value={currency} />
      {configuration ? <input type="hidden" name="configuration" value={JSON.stringify(configuration)} /> : null}
      <input type="text" name="website" tabIndex={-1} autoComplete="off" className="hidden" aria-hidden="true" />
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Name" error={err("name")} required><Input name="name" required maxLength={120} autoComplete="name" /></Field>
        <Field label="Work email" error={err("email")} required><Input name="email" type="email" required maxLength={254} autoComplete="email" /></Field>
        <Field label="Company" error={err("company")}><Input name="company" maxLength={160} autoComplete="organization" /></Field>
        <Field label="Phone" error={err("phone")}><Input name="phone" maxLength={40} autoComplete="tel" /></Field>
      </div>
      <Field label={compact ? "Anything we should know?" : "Your requirements"} error={err("requirements")} required hint="At least 20 characters.">
        <Textarea name="requirements" rows={compact ? 5 : 6} required minLength={20} maxLength={5000} defaultValue={compact ? `${summary}\n\n` : ""} />
      </Field>
      <FormAlert state={state} />
      <div><SubmitButton>{compact ? "Send to our team" : "Request quote"}</SubmitButton></div>
    </form>
  );
}
