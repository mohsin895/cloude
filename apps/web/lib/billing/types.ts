/* Types for the Phase 08 billing endpoints (portal and staff finance console). Money is always in
   minor units with its currency; dates are ISO-8601 strings. */

export type PayMethod = { code: string; name: string; driver: string; test_mode: boolean; balance_minor: number | null };

export type TaxLine = { name: string; rate_percent: string; inclusive: boolean; taxable_minor: number; tax_minor: number };

export type CreditNoteRow = { id: string; number: string; reason: string; total_minor: number; issued_at: string; applied_to: string; kind?: string };

export type OpenPayment = { id: string; method: string; reference: string; reported: boolean; instructions: string | null };

export type PortalSubscription = {
  id: string; status: string; billing_model: "advance" | "hourly_arrears"; cycle: string; currency: string; amount_minor: number; auto_renew: boolean;
  current_period_start: string; current_period_end: string; cancel_at: string | null; suspended_at: string | null;
  service: { id: string; label: string | null; status: string; product: string; plan: string };
  plans: { id: string; name: string; amount_minor: number; current: boolean }[];
  schedules: { id: string; action: string; effective_at: string; plan: string | null; invoice_id: string | null }[];
  usage_this_month: { metric: string; quantity: string }[];
  invoices: { id: string; number: string; kind: string; status: string; total_minor: number; issued_at: string; period_start: string | null }[];
  can_manage: boolean;
};

export type ChangePreview = {
  direction: "upgrade" | "downgrade" | "same"; current_minor: number; new_minor: number; currency: string; cycle: string; period_end: string; fraction: string;
  charge_minor: number; credit_minor: number; plan: { id: string; name: string };
};

export type AdminInvoiceRow = {
  id: string; number: string | null; kind: string; status: string; currency: string; total_minor: number; paid_minor: number; balance_minor: number;
  issued_at: string | null; due_at: string | null; period_start: string | null; period_end: string | null; organization?: string;
};

export type AdminInvoice = AdminInvoiceRow & {
  organization: { id: string; name: string; country_code: string | null; tax_id: string | null; billing_email: string | null } | null;
  billing_address: Record<string, string> | null; customer: Record<string, string> | null; notes: string | null; order_id: string | null; subscription_id: string | null;
  subtotal_minor: number; tax_minor: number; credited_minor: number; fx_rate: string | null; reporting_currency: string | null; sent_at: string | null;
  lines: { id: string; kind: string; description: string; quantity: string; unit_amount_minor: number; tax_name: string | null; tax_rate_percent: string; tax_inclusive: boolean; tax_minor: number; total_minor: number; revenue_account: string | null; period_start: string | null; period_end: string | null }[];
  tax_breakdown: TaxLine[];
  credit_notes: CreditNoteRow[];
  payments: { id: string; reference: string; gateway: string | null; method: string; status: string; amount_minor: number; verification_method: string | null; verified_at: string | null; customer_reference: string | null; needs_review: boolean; review_reason: string | null; order_id: string | null; refundable_minor: number }[];
  refunds: { id: string; payment_id: string; amount_minor: number; status: string; reason: string; destination: string; gateway_ref: string | null; requested_by: string | null }[];
  ledger: { id: string; type: string; description: string | null; at: string; reverses: string | null; entries: { account: string; debit_minor: number; credit_minor: number }[] }[];
  reminders: string[];
};

export type AdminSubscriptionRow = {
  id: string; organization: string; organization_id: string; service: string | null; service_status: string; plan: string | null; status: string; billing_model: string;
  cycle: string; currency: string; amount_minor: number; current_period_end: string; auto_renew: boolean; renewal_invoiced: boolean;
};

export type Analytics = {
  reporting_currency: string; timezone: string; mrr: Record<string, string>; mrr_reporting: string; arr_reporting: string; active_subscriptions: number;
  churn: { active_at_month_start: number; cancelled_this_month: number; rate_percent: string };
  months: { month: string; label: string; revenue: Record<string, string>; tax: Record<string, string>; invoiced: Record<string, string>; collected: Record<string, string>;
    revenue_reporting: string; invoiced_reporting: string; collected_reporting: string }[];
  aging: Record<string, Record<string, string>>;
  revenue_by_account: { code: string; name: string; currency: string; amount: string }[];
  wallet_liability: Record<string, string>;
  unconverted_currencies: string[];
};

export type Integrity = { generated_at: string; ok: boolean; checks: { key: string; label: string; ok: boolean; detail: string; rows: Record<string, unknown>[] }[] };

export const KIND_LABEL: Record<string, string> = {
  one_time: "One-time", recurring: "Recurring", renewal: "Renewal", usage: "Usage", order: "Order", deposit: "Add funds", proration: "Plan change",
};

export const AGING_LABEL: Record<string, string> = { current: "Not yet due", "1_30": "1–30 days", "31_60": "31–60 days", "61_90": "61–90 days", over_90: "Over 90 days" };

/** "1234.50" → 123450. Returns null for anything that is not a plain decimal with at most two places. */
export function toMinor(v: string): number | null {
  const t = v.trim();
  if (!/^\d+(\.\d{1,2})?$/.test(t)) return null;
  const [a, b = ""] = t.split(".");
  return Number(a) * 100 + Number((b + "00").slice(0, 2));
}

/** Decimal strings from the API (reporting amounts) to minor units for display. */
export function decToMinor(v: string | null | undefined): number {
  if (!v) return 0;
  const n = Number(v);
  return Number.isFinite(n) ? Math.round(n * 100) : 0;
}
