/* Display helpers for the management console. Amounts from the API are decimal strings in major units; they are
   formatted for reading only — nothing here is used for arithmetic. */
export function amt(value: string | number | null | undefined, currency: string): string {
  if (value === null || value === undefined || value === "") return "—";
  const n = Number(value);
  if (!Number.isFinite(n)) return String(value);
  try {
    return new Intl.NumberFormat("en", { style: "currency", currency, currencyDisplay: "code", maximumFractionDigits: 2 }).format(n).replace(/\u00a0/g, " ");
  } catch {
    return `${currency} ${n.toFixed(2)}`;
  }
}

export function pct(value: string | number | null | undefined, digits = 1): string {
  if (value === null || value === undefined || value === "") return "—";
  const n = Number(value);
  return Number.isFinite(n) ? `${n.toFixed(digits).replace(/\.0+$/, "")}%` : "—";
}

export function num(value: number | string | null | undefined): string {
  if (value === null || value === undefined || value === "") return "—";
  const n = Number(value);
  return Number.isFinite(n) ? new Intl.NumberFormat("en").format(n) : "—";
}

export function hours(value: number | null | undefined): string {
  if (value === null || value === undefined) return "—";
  return value < 1 ? `${Math.round(value * 60)} min` : `${value.toFixed(1)} h`;
}

/** Percentage change between two decimal strings, as a signed label; null when it is not meaningful. */
export function change(now: string | undefined, before: string | undefined): string | undefined {
  const a = Number(now), b = Number(before);
  if (!Number.isFinite(a) || !Number.isFinite(b) || b === 0) return undefined;
  const d = ((a - b) / b) * 100;
  return `${d >= 0 ? "+" : "-"}${Math.abs(d).toFixed(1)}%`;
}
