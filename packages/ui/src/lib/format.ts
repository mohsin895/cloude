/* Deterministic money formatting (identical on server and client, so no hydration mismatch).
   Amounts are passed as major units here for display only; billing code stores integer minor units. */

const symbols = { BDT: "৳", USD: "$" } as const;
export type Currency = keyof typeof symbols;

function group(intPart: string, style: "south-asian" | "western") {
  if (style === "western" || intPart.length <= 3) return intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ",");
  const last3 = intPart.slice(-3);
  const rest = intPart.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ",");
  return `${rest},${last3}`;
}

/** formatMoney(150000, "BDT") → "৳1,50,000.00" (lakh grouping) · formatMoney(1500, "USD") → "$1,500.00" */
export function formatMoney(amount: number, currency: Currency, opts: { decimals?: number; code?: boolean } = {}) {
  const decimals = opts.decimals ?? 2;
  const neg = amount < 0;
  const [i, f] = Math.abs(amount).toFixed(decimals).split(".");
  const body = group(i!, currency === "BDT" ? "south-asian" : "western") + (f ? `.${f}` : "");
  const s = opts.code ? `${currency} ${body}` : `${symbols[currency]}${body}`;
  return neg ? `-${s}` : s;
}

/** Minor units (bigint-safe integers from the API) → display string. */
export function formatMinor(minor: number, currency: Currency, opts?: { decimals?: number; code?: boolean }) {
  return formatMoney(minor / 100, currency, opts);
}
