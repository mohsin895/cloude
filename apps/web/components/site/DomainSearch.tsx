"use client";
import * as React from "react";
import { Badge, Button, Icon, Input, Spinner, formatMinor, cn } from "@nelsis/ui";
import type { DomainCheckResult } from "@/lib/api/types";
import { useCurrency } from "./CurrencyProvider";
import { AddDomainButton } from "./AddDomainButton";

/* Domain availability search. Calls our own /api/domains/check route, which validates,
   rate-limits and forwards to Laravel; the Laravel URL never reaches the browser.
   A result is never shown as "available" unless the registrar check said so. Names the registrar could
   not check can still be ordered: the cart says availability is confirmed after payment. */


export function DomainSearch({ initialQuery = "", size = "lg", autoSearch = false, readQueryParam = false, className }: { initialQuery?: string; size?: "md" | "lg"; autoSearch?: boolean; readQueryParam?: boolean; className?: string }) {
  const { currency } = useCurrency();
  const [q, setQ] = React.useState(initialQuery);
  const [state, setState] = React.useState<{ status: "idle" | "loading" | "done" | "error"; results: DomainCheckResult[]; message?: string }>({ status: "idle", results: [] });
  const inputId = React.useId();

  const search = React.useCallback(async (query: string) => {
    const v = query.trim();
    if (!v) { setState({ status: "error", results: [], message: "Type a name to search, for example yourbrand or yourbrand.com." }); return; }
    setState((s) => ({ ...s, status: "loading", message: undefined }));
    try {
      const res = await fetch("/api/domains/check", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ query: v }) });
      const body = (await res.json()) as { results?: DomainCheckResult[]; message?: string };
      if (!res.ok) { setState({ status: "error", results: [], message: body.message ?? "Search failed. Please try again." }); return; }
      setState({ status: "done", results: body.results ?? [] });
    } catch {
      setState({ status: "error", results: [], message: "We couldn't reach the domain service. Check your connection and try again." });
    }
  }, []);

  React.useEffect(() => { if (autoSearch && initialQuery) void search(initialQuery); }, [autoSearch, initialQuery, search]);
  // ?q= support (site search action) without making the page dynamic.
  React.useEffect(() => {
    if (!readQueryParam) return;
    const fromUrl = new URLSearchParams(window.location.search).get("q");
    if (fromUrl) { setQ(fromUrl); void search(fromUrl); }
  }, [readQueryParam, search]);

  return (
    <div className={cn("flex flex-col gap-4", className)}>
      <form role="search" aria-label="Domain availability" onSubmit={(e) => { e.preventDefault(); void search(q); }}
        className="nc-glass flex items-center gap-2 rounded-xl p-2 elevation-md">
        <label htmlFor={inputId} className="sr-only">Domain name</label>
        <Input id={inputId} value={q} onChange={(e) => setQ(e.target.value)} size={size} placeholder="Find your domain, e.g. yourbrand.com" autoComplete="off" spellCheck={false}
          leading={<Icon name="search" />} wrapperClassName="flex-1" className="border-transparent bg-transparent elevation-none" maxLength={253} />
        <Button type="submit" size={size} loading={state.status === "loading"}>Search</Button>
      </form>

      <div aria-live="polite" aria-busy={state.status === "loading"}>
        {state.status === "error" ? <p className="type-body-sm text-danger">{state.message}</p> : null}
        {state.status === "loading" && state.results.length === 0 ? <p className="flex items-center gap-2 type-body-sm text-ink-muted"><Spinner size="sm" /> Checking availability…</p> : null}
        {state.results.length ? (
          <ul className="divide-y divide-line overflow-hidden rounded-lg border border-line bg-surface">
            {state.results.map((r, i) => {
              const price = r.prices.find((p) => p.currency === currency) ?? r.prices[0];
              return (
                <li key={r.domain} className={cn("flex flex-wrap items-center gap-3 px-4 py-3", i === 0 && r.status === "available" && "bg-success-soft/40")}>
                  <span className="type-mono-md min-w-0 flex-1 truncate text-ink">{r.domain}</span>
                  {r.status === "available" ? (
                    <>
                      {r.premium ? <Badge tone="warning">Premium</Badge> : <Badge tone="success" dot>Available</Badge>}
                      {price ? <span className="type-body-md font-semibold tabular-nums text-ink">{formatMinor(price.register_minor, price.currency, { decimals: price.currency === "BDT" ? 0 : 2 })}<span className="type-body-sm font-normal text-ink-muted">/yr</span></span> : null}
                      {r.premium ? <a href={`/contact?domain=${encodeURIComponent(r.domain)}`} className="type-label rounded-md px-3 py-1.5 text-primary hover:underline">Ask sales</a> : <AddDomainButton domain={r.domain} />}
                    </>
                  ) : r.status === "taken" ? (
                    <Badge tone="neutral">Taken</Badge>
                  ) : r.status === "invalid" ? (
                    <span className="type-body-sm text-danger">Not a valid domain name</span>
                  ) : (
                    <>
                      <span className="type-body-sm flex-1 text-ink-muted">Availability is confirmed after you order</span>
                      <AddDomainButton domain={r.domain} />
                    </>
                  )}
                </li>
              );
            })}
          </ul>
        ) : null}
      </div>
    </div>
  );
}
