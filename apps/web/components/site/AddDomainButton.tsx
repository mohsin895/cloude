"use client";
import * as React from "react";
import Link from "next/link";
import { Button, Icon } from "@nelsis/ui";
import { addToCartAction } from "@/app/(site)/cart/actions";
import { cartChanged } from "./CartLink";
import { useCurrency } from "./CurrencyProvider";

/* Adds a domain registration, transfer or renewal to the cart. A transfer needs the authorization (EPP) code from the current registrar; it is sent once, encrypted at rest, and wiped after the registrar accepts it. The cart prices it from the TLD price list. */
export function AddDomainButton({ domain, kind = "domain_register", label = "Add to cart", years = 1, authCode }: { domain: string; kind?: "domain_register" | "domain_transfer" | "domain_renew"; label?: string; years?: number; authCode?: string }) {
  const { currency } = useCurrency();
  const [state, setState] = React.useState<{ status: "idle" | "busy" | "added" | "error"; message?: string }>({ status: "idle" });
  if (state.status === "added") {
    return <Link href="/cart" className="type-label inline-flex items-center gap-1 rounded-md px-3 py-1.5 text-success hover:underline"><Icon name="check" size="sm" /> In cart</Link>;
  }
  return (
    <span className="inline-flex flex-col items-end">
      <Button size="sm" loading={state.status === "busy"} disabled={kind === "domain_transfer" && !(authCode && authCode.trim().length >= 4)} onClick={async () => {
        setState({ status: "busy" });
        const r = await addToCartAction(kind === "domain_transfer" ? { kind, domain, years: 1, currency, config: { auth_code: (authCode ?? "").trim() } } : { kind, domain, years, currency });
        if (r.ok) { setState({ status: "added" }); cartChanged(); } else setState({ status: "error", message: r.issues?.[0] ?? r.message });
      }}>{label}</Button>
      {state.status === "error" ? <span className="type-caption mt-1 max-w-[260px] text-right text-danger" role="alert">{state.message}</span> : null}
    </span>
  );
}
