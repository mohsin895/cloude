/* Public API contract (Laravel, /api/v1/public). Mirrors docs/api/public-api.openapi.yaml.
   Money is always integer minor units + ISO 4217 currency. */

export type CurrencyCode = "BDT" | "USD";
export type BillingCycle = "hourly" | "monthly" | "quarterly" | "semiannual" | "annual" | "biennial" | "triennial";
export type ProductKind = "hosting" | "server" | "domain" | "email" | "addon" | "service";

export interface Envelope<T> {
  data: T;
  meta?: { demo?: boolean; generated_at?: string };
}

export interface SiteConfig {
  name: string;
  legal_name: string;
  tagline: string;
  support: { email: string; phone: string | null; hours: string };
  address: { line1: string; city: string; country: string } | null;
  /** Contractual uptime target from the published SLA. Null until the SLA is approved. */
  sla: { uptime_target_percent: number | null; credit_policy: string | null };
  currencies: CurrencyCode[];
  default_currency: CurrencyCode;
  features: { ai_assistant: FeatureStatus; live_chat: FeatureStatus; api_access: FeatureStatus };
  social: { label: string; url: string }[];
}
export type FeatureStatus = "live" | "beta" | "planned";

export interface Category {
  slug: string;
  name: string;
  kind: ProductKind;
  summary: string;
  plan_count: number;
  /** Lowest monthly-equivalent price per currency; empty when the category is quote-only. */
  starting_prices: Money[];
}

export interface Money {
  amount_minor: number;
  currency: CurrencyCode;
  cycle: BillingCycle;
}

export interface PlanPrice {
  cycle: BillingCycle;
  currency: CurrencyCode;
  amount_minor: number;
  setup_fee_minor: number;
  /** Price before a promotion; show crossed out only when present. */
  regular_amount_minor: number | null;
}

export interface PlanSpec {
  key: string; // cpu, ram, storage, bandwidth, websites, mailboxes, gpu …
  label: string;
  value: string;
  unit?: string | null;
}

export interface Plan {
  id: string;
  slug: string;
  name: string;
  tagline: string | null;
  category_slug: string;
  featured: boolean;
  specs: PlanSpec[];
  features: string[];
  prices: PlanPrice[];
  /** Location codes (see Location.code) where the plan can be deployed. */
  locations: string[];
  availability: "available" | "limited" | "sold_out" | "quote";
  order_url: string;
}

export interface CategoryPlans {
  category: Category;
  plans: Plan[];
}

export interface Tld {
  tld: string; // ".com"
  prices: { currency: CurrencyCode; register_minor: number | null; renew_minor: number | null; transfer_minor: number | null }[];
  privacy_available: boolean;
  promo: boolean;
  /** Registry-managed extensions (e.g. .bd) that are processed manually. */
  manual: boolean;
}

export interface DomainCheckResult {
  domain: string;
  status: "available" | "taken" | "unknown" | "invalid";
  premium: boolean;
  prices: { currency: CurrencyCode; register_minor: number }[];
}

export interface TransferCheckResult {
  domain: string;
  eligible: boolean;
  reasons: string[];
  prices: { currency: CurrencyCode; transfer_minor: number }[];
}

export interface Location {
  code: string;
  city: string;
  country: string;
  country_code: string;
  region: "asia" | "europe" | "north-america" | "south-america" | "oceania" | "africa" | "middle-east";
  lat: number;
  lon: number;
  products: string[]; // category slugs available here
  status: "live" | "coming_soon";
}

/** Only real, consented customer quotes are published by the CMS. */
export interface Testimonial {
  id: string;
  quote: string;
  author_name: string;
  author_title: string | null;
  company: string | null;
  source_url: string | null;
}

export interface Faq {
  id: string;
  question: string;
  answer_md: string;
}

export interface PostSummary {
  slug: string;
  title: string;
  excerpt: string;
  category: string;
  author: string;
  published_at: string;
  reading_minutes: number;
}
export interface Post extends PostSummary {
  body_md: string;
  updated_at: string;
}
export interface Paginated<T> {
  items: T[];
  page: number;
  pages: number;
  total: number;
}

export interface KbArticleSummary {
  slug: string;
  title: string;
  summary: string;
  kind?: "article" | "troubleshooting";
  product_scope?: string | null;
}
export interface KbSearchHit extends KbArticleSummary { category: string }
export interface KbCategory {
  slug: string;
  name: string;
  description: string;
  articles: KbArticleSummary[];
}
export interface KbArticle extends KbArticleSummary {
  category_slug: string;
  category_name: string;
  body_md: string;
  updated_at: string;
  helpful?: { yes: number; no: number };
  related?: { slug: string; title: string; kind: string }[];
}

export interface CmsPage {
  slug: string;
  title: string;
  body_md: string;
  status: "draft" | "published";
  version: string;
  effective_date: string | null;
  updated_at: string;
}

export interface ContactRequest {
  name: string;
  email: string;
  company?: string;
  topic: "sales" | "enterprise" | "support" | "billing" | "partnership" | "abuse";
  message: string;
}

export type StatusState = "operational" | "maintenance" | "degraded" | "partial_outage" | "major_outage";
export interface StatusIncident {
  id: string; title: string; kind: "incident" | "maintenance"; status: string; impact: string;
  started_at: string | null; scheduled_end_at: string | null; resolved_at: string | null;
  components: { slug: string; name: string; impact: string }[];
  updates: { status: string; body: string; at: string }[];
}
export interface StatusSummary {
  overall: StatusState; notice: string; generated_at: string;
  components: { id: string; slug: string; name: string; group: string | null; description: string | null; state: StatusState }[];
  incidents: StatusIncident[]; maintenance: StatusIncident[];
}
