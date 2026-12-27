"use client";
import Link from "next/link";
import { Badge, formatMinor } from "@nelsis/ui";
import type { Tld } from "@/lib/api/types";
import { useCurrency, CurrencySwitch } from "./CurrencyProvider";

export function TldTable({ tlds }: { tlds: Tld[] }) {
  const { currency } = useCurrency();
  const fmt = (v: number | null | undefined) => (v == null ? "—" : formatMinor(v, currency, { decimals: currency === "BDT" ? 0 : 2 }));
  return (
    <div className="flex flex-col gap-3">
      <div className="flex justify-end"><CurrencySwitch /></div>
      <div className="overflow-x-auto rounded-lg border border-line bg-surface">
        <table className="w-full min-w-[560px] border-collapse type-body-sm">
          <caption className="sr-only">Domain extension prices per year in {currency}</caption>
          <thead className="bg-surface-sunken">
            <tr>
              {["Extension", "Register", "Renew", "Transfer", "Privacy"].map((h, i) => (
                <th key={h} scope="col" className={`px-4 py-3 type-overline text-ink-muted ${i === 0 ? "text-left" : i === 4 ? "text-center" : "text-right"}`}>{h}</th>
              ))}
            </tr>
          </thead>
          <tbody>
            {tlds.map((t) => {
              const p = t.prices.find((x) => x.currency === currency);
              return (
                <tr key={t.tld} className="border-t border-line">
                  <th scope="row" className="px-4 py-3 text-left">
                    {!t.manual && t.prices.some((x) => x.register_minor != null)
                      ? <Link href={`/domains/tld/${t.tld.replace(/^\./, "").toLowerCase()}`} className="type-mono-md text-ink underline-offset-4 hover:underline" aria-label={`${t.tld} domain details`}>{t.tld}</Link>
                      : <span className="type-mono-md text-ink">{t.tld}</span>}
                    {t.promo ? <Badge tone="primary" className="ml-2">First-year offer</Badge> : null}
                  </th>
                  {t.manual ? (
                    <td colSpan={3} className="px-4 py-3 text-right text-ink-muted">Processed manually through the registry · <a href="/contact?topic=sales" className="text-primary underline underline-offset-4">contact sales</a></td>
                  ) : (
                    <>
                      <td className="px-4 py-3 text-right font-semibold tabular-nums text-ink">{fmt(p?.register_minor)}</td>
                      <td className="px-4 py-3 text-right tabular-nums text-ink">{fmt(p?.renew_minor)}</td>
                      <td className="px-4 py-3 text-right tabular-nums text-ink">{fmt(p?.transfer_minor)}</td>
                    </>
                  )}
                  <td className="px-4 py-3 text-center">{t.privacy_available ? <span className="text-success">Available</span> : <span className="text-ink-subtle">Not offered by registry</span>}</td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
      <p className="type-body-sm text-ink-subtle">Prices per year. The renewal price applies from the second year; first-year offers are marked.</p>
    </div>
  );
}
