"use client";
import * as React from "react";
import type { CurrencyCode } from "@/lib/api/types";

/* Visitor's display currency. Pages are rendered once (static/ISR) with prices in every currency;
   this context only chooses which one to show, so switching never refetches or breaks caching.
   BDT is the default for the first render on server and client, so hydration always matches. */

const KEY = "nc-currency";
const Ctx = React.createContext<{ currency: CurrencyCode; setCurrency: (c: CurrencyCode) => void }>({ currency: "BDT", setCurrency: () => {} });

export function CurrencyProvider({ children }: { children: React.ReactNode }) {
  const [currency, setC] = React.useState<CurrencyCode>("BDT");
  React.useEffect(() => {
    try {
      const saved = localStorage.getItem(KEY);
      if (saved === "USD" || saved === "BDT") setC(saved);
    } catch { /* storage unavailable */ }
  }, []);
  const setCurrency = React.useCallback((c: CurrencyCode) => {
    setC(c);
    try { localStorage.setItem(KEY, c); } catch { /* ignore */ }
  }, []);
  return <Ctx.Provider value={{ currency, setCurrency }}>{children}</Ctx.Provider>;
}

export const useCurrency = () => React.useContext(Ctx);

export function CurrencySwitch({ className }: { className?: string }) {
  const { currency, setCurrency } = useCurrency();
  return (
    <div role="radiogroup" aria-label="Display currency" className={`inline-flex rounded-full border border-line bg-surface-sunken p-0.5 ${className ?? ""}`}>
      {(["BDT", "USD"] as const).map((c) => (
        <button
          key={c}
          type="button"
          role="radio"
          aria-checked={currency === c}
          onClick={() => setCurrency(c)}
          className={`type-label h-7 rounded-full px-3 transition-colors ${currency === c ? "bg-surface text-ink elevation-xs" : "text-ink-subtle hover:text-ink"}`}
        >
          {c === "BDT" ? "৳ BDT" : "$ USD"}
        </button>
      ))}
    </div>
  );
}
