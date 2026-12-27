/* Types for the Phase 06 catalog and pricing endpoints. Money is integer minor units. */

export type AttributeValue = {
  key: string; label: string; unit: string | null; data_type: "integer" | "decimal" | "text" | "boolean" | "enum" | "list";
  value: string; number: number | null; unlimited: boolean; bool: boolean | null; list: string[] | null; highlight: boolean; comparable: boolean; filterable: boolean;
};

export type PlanLocation = { code: string; city: string; country_code: string; status: "available" | "limited" | "sold_out" | "coming_soon"; capacity: "not_tracked" | "unverified" | "ok" | "insufficient"; free_instances: number | null };

export type ProductPrice = { cycle: string; currency: string; amount_minor: number; setup_fee_minor: number; regular_amount_minor: number | null; label: string | null; ends_at: string | null };

export type ProductPlan = {
  id: string; slug: string; name: string; tagline: string | null; description: string | null; featured: boolean; availability: "available" | "limited" | "sold_out" | "quote";
  listed: boolean; attributes: AttributeValue[]; features: string[]; prices: ProductPrice[]; locations: PlanLocation[]; order_url: string;
};

export type OptionPrice = { cycle: string; currency: string; amount_minor: number; setup_fee_minor: number };
export type ProductOption = {
  key: string; label: string; description: string | null; type: "select" | "quantity" | "boolean"; required: boolean; unit: string | null;
  min_quantity: number | null; max_quantity: number | null; step: number; plan_ids: string[] | null;
  values: { value: string; label: string; is_default: boolean; included: boolean; prices: OptionPrice[] }[];
};
export type ProductAddon = { slug: string; name: string; description: string | null; billing: "recurring" | "one_time"; max_quantity: number; prices: (OptionPrice & { cycle: string | null })[] };

export type ProductDetail = {
  product: { id: string; slug: string; name: string; summary: string | null; description: string | null; kind: string; attribute_set: string; requires_location: boolean; requires_domain: boolean; quote_only: boolean; group: { slug: string; name: string } | null };
  attributes: { key: string; label: string; unit: string | null; data_type: string; help: string | null; comparable: boolean; filterable: boolean }[];
  plans: ProductPlan[];
  options: ProductOption[];
  addons: ProductAddon[];
  cycles: { code: string; label: string; months: number }[];
  promotions: { name: string | null; description: string | null; type: string; value: string | null; currency: string | null; ends_at: string | null; cycles: string[] | null; min_term_months: number | null }[];
  countries: { code: string; name: string }[];
};

export type QuoteIssue = { code: string; message: string };
export type QuoteLine = { kind: "plan" | "option" | "addon"; key: string; label: string; quantity: number; recurring_minor: number; setup_minor: number; regular_minor: number | null; note: string | null };
export type Quote = {
  orderable: boolean; issues: QuoteIssue[]; warnings: string[];
  plan?: { id: string; slug: string; name: string; product: { slug: string; name: string } };
  cycle?: string; billing_unit?: "hour" | "cycle"; months?: number; currency?: string; quantity?: number; country?: string | null;
  pricing_region?: { code: string; name: string } | null; location?: { code: string; city: string; country_code: string } | null; contract_price?: boolean;
  lines: QuoteLine[];
  discounts: { id: string; code: string | null; name: string; description: string | null; kind: string; amount_minor: number; renewal_amount_minor: number; duration: "first_cycle" | "forever" | "cycles"; cycles: number | null }[];
  taxes: { name: string; rate_percent: string; inclusive: boolean; amount_minor: number; renewal_amount_minor: number }[];
  totals: { recurring_minor: number; setup_minor: number; discount_minor: number; tax_minor: number; tax_inclusive: boolean; due_today_minor: number; renewal_minor: number; monthly_equivalent_minor: number | null } | null;
};

export type CatalogPlan = {
  id: string; slug: string; name: string; tagline: string | null; featured: boolean; availability: string;
  product: { id: string; slug: string; name: string; attribute_set: string };
  attributes: AttributeValue[]; locations: PlanLocation[];
  price: { cycle: string; currency: string; amount_minor: number; monthly_equivalent_minor: number } | null;
};
export type Facet = { key: string; label: string; unit: string | null; min: number; max: number };
export type CompareResult = { plans: CatalogPlan[]; rows: { key: string; label: string; values: (string | null)[]; best: number | null }[] };
export type RecommendedPlan = CatalogPlan & { reasons: string[]; gaps: { need: string; wanted: number; has: number | null; label: string }[]; fit: number };
export type Recommendation = { match: "exact" | "closest" | "none"; recommended: RecommendedPlan | null; alternatives: RecommendedPlan[]; needs: Record<string, number>; message?: string };

export const ATTRIBUTE_SETS: Record<string, string> = { hosting: "Hosting", server: "Servers (VPS, VDS, dedicated)", gpu: "GPU servers", email: "Business email", ssl: "SSL", backup: "Backup", cdn: "CDN" };
