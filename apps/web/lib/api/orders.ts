/* Types for the cart, checkout and orders API (Phase 07). Amounts are integer minor units. */
import type { QuoteLine } from "./catalog";

export type Totals = { recurring_minor: number; setup_minor: number; discount_minor: number; tax_minor: number; tax_inclusive: boolean; due_today_minor: number; renewal_minor: number; monthly_equivalent_minor?: number | null };

export type CartItem = {
  id: string; kind: "service" | "domain_register" | "domain_transfer" | "domain_renew"; has_auth_code?: boolean; quantity: number; cycle: string | null; years: number | null; domain: string | null;
  config: { location?: string | null; options?: Record<string, string | number | boolean>; addons?: { slug: string; quantity?: number }[] } | Record<string, never>;
  plan: { id: string; slug: string; name: string; requires_domain: boolean } | null;
  product: { slug: string; name: string } | null;
  title: string; location: { code: string; city: string; country_code: string } | null;
  lines: (QuoteLine | { kind: "domain"; key: string; label: string; quantity: number; recurring_minor: number; setup_minor: number; regular_minor: null; note: null })[];
  discounts: { name: string; code: string | null; amount_minor: number }[];
  taxes: { name: string; rate_percent: string; inclusive: boolean; amount_minor: number }[];
  totals: Totals | null; issues: { code: string; message: string }[]; warnings: string[];
};

export type Cart = {
  id: string | null; currency: string; country: string | null;
  coupon: { code: string; applied: boolean; message: string | null } | null;
  items: CartItem[]; count: number;
  totals: Omit<Totals, "recurring_minor" | "monthly_equivalent_minor">;
  issues: string[]; checkout_ready: boolean; expires_at: string | null;
};

export type Country = { code: string; name: string };

export type PaymentMethod = { code: string; name: string; description: string | null; driver: "wallet" | "bank_transfer" | "sslcommerz" | "sandbox"; test_mode: boolean; balance_minor: number | null };

export type Address = { line1?: string; line2?: string | null; city?: string; region?: string | null; postal_code?: string | null; country?: string | null };

export type CheckoutOptions = {
  cart: Cart; payment_methods: PaymentMethod[];
  contact: { name: string; email: string; phone: string | null; email_verified: boolean };
  company: { name: string | null; tax_id: string | null };
  billing_address: Address;
  countries: Country[];
  terms: { version: string; url: string; refund_policy_url: string };
};

export const ORDER_STATUS_LABEL: Record<string, string> = {
  pending: "Pending", awaiting_payment: "Awaiting payment", paid: "Paid", processing: "Processing", provisioning: "Provisioning",
  active: "Active", failed: "Needs attention", cancelled: "Cancelled", refunded: "Refunded",
};
export const ORDER_STATUS_TONE: Record<string, "neutral" | "info" | "success" | "warning" | "danger"> = {
  pending: "neutral", awaiting_payment: "warning", paid: "info", processing: "info", provisioning: "info", active: "success", failed: "danger", cancelled: "neutral", refunded: "neutral",
};

export type OrderSummary = {
  id: string; number: string; status: string; status_label: string; currency: string; total_minor: number; renewal_total_minor: number;
  placed_at: string | null; payment_due_at: string | null; payment_method: string | null; on_hold: boolean; item_count: number;
  organization?: string; contact_email?: string | null;
};

export type OrderPayment = {
  id: string; reference: string | null; attempt: number; method: string; gateway: string | null; status: string; amount_minor: number; currency: string;
  failure_reason: string | null; created_at: string; verified_at: string | null; customer_reference: string | null; reported_at: string | null;
  verification_method?: string | null; gateway_txn_id?: string | null; needs_review?: boolean; review_reason?: string | null; refundable_minor?: number;
};

export type OrderItem = {
  id: string; kind: string; description: string; status: string; quantity: number; cycle: string | null; years: number | null; domain: string | null; location: string | null;
  lines: { kind: string; label: string; recurring_minor?: number; setup_minor?: number; amount_minor?: number; quantity?: number }[];
  total_minor: number; tax_minor: number; discount_minor: number; renewal_minor: number; failure_reason: string | null;
  services: { id: string; instance: number; status: string; label: string | null; provider_ref?: string | null; jobs?: { id: string; action: string; status: string; attempts: number; error: string | null; manual: boolean; created_at: string }[] }[];
};

export type OrderDetail = OrderSummary & {
  subtotal_minor: number; discount_minor: number; tax_minor: number; coupon_code: string | null; country: string | null;
  contact: { name?: string; email?: string; phone?: string }; company: { name?: string; tax_id?: string } | null; billing_address: Address;
  terms: { version: string; accepted_at: string }; paid_at: string | null; activated_at: string | null; cancelled_at: string | null; cancel_reason: string | null;
  items: OrderItem[];
  invoice: { id: string; number: string | null; status: string; total_minor: number; paid_minor: number } | null;
  payments: OrderPayment[];
  open_payment: { id: string; method: string; reference: string | null; status: string; instructions: string | null; reported: boolean } | null;
  can_pay: boolean; can_cancel: boolean;
  timeline: { at: string; type: string; status: string | null; message: string; detail: string | null; internal: boolean; actor: string | null }[];
  can_manage?: boolean; payment_methods?: PaymentMethod[];
  // staff only
  organization?: { id: string; name: string; slug: string; status: string } | null; placed_by?: { id: string; name: string; email: string } | null;
  ip?: string | null; user_agent?: string | null; hold?: { at: string; reason: string } | null; transitions?: string[];
  refunds?: { id: string; payment_id: string; amount_minor: number; status: string; reason: string; destination: string; gateway_ref: string | null; decision_note: string | null; requested_by: string | null; approved_by: string | null; created_at: string }[];
};

export type PayNext = { type: "redirect"; url: string } | { type: "instructions"; instructions: string; reference: string } | { type: "completed" };

export const PERIOD_LABEL: Record<string, string> = { hourly: "hour", monthly: "month", quarterly: "quarter", semiannual: "6 months", annual: "year", biennial: "2 years", triennial: "3 years" };
