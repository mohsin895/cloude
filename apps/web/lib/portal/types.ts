/* Shapes returned by the Laravel customer portal API (/api/v1/organizations/{org}/…). Money is integer minor units. */

export type Money = { currency: string; amount_minor: number };

export type ServiceType = "hosting" | "vps" | "vds" | "gpu" | "dedicated" | "email" | "domain" | "ssl" | "backup" | "cdn" | "custom";

export type ServiceRow = {
  id: string; name: string; type: ServiceType; status: string; suspension_reason: string | null;
  product: { slug: string; name: string }; plan: { slug: string; name: string };
  location: { code: string; city: string; country_code: string } | null;
  hostname: string | null; primary_ip: string | null; domain: string | null; power_state: "running" | "stopped" | "unknown" | null;
  resources: { vcpu: number; ram_mb: number; disk_gb: number } | null;
  billing: { subscription_id: string; cycle: string; currency: string; amount_minor: number; auto_renew: boolean; next_due_at: string | null; cancel_at: string | null } | null;
  cancel_requested_at: string | null; activated_at: string | null; created_at: string;
};

export type ServiceDetail = ServiceRow & {
  server?: { hostname: string; virtualization: string; power_state: string; console_available: boolean; os: string | null; ip_addresses: { address: string; version: number; primary: boolean; rdns: string | null }[]; gpus: { model: string; memory_gb: number; count: number }[] };
  hosting?: { id?: string; status?: string; managed?: boolean; username: string; primary_domain: string; disk_limit_mb: number | null; bandwidth_limit_mb: number | null; usage: Record<string, number> | null; usage_synced_at: string | null };
  specs: { key: string; label: string; value: string; unit: string | null }[];
  metrics: string[];
  jobs: { id: string; action: string; operation: string | null; status: string; created_at: string; finished_at: string | null }[];
  open_tickets: number;
  can_manage: boolean;
};

export type UsageSeries = { metric: string; range: string; unit: string; points: { t: string; v: number; max: number }[] };

export type DomainRow = {
  id: string; fqdn: string; tld: string; status: string; service_id: string; registered_at: string | null; expires_at: string | null;
  days_to_expiry: number | null; auto_renew: boolean; locked: boolean; privacy: boolean;
};
export type DomainCapabilities = {
  managed: boolean; renew: boolean; nameservers: boolean; lock: boolean; privacy: boolean; dnssec: boolean; transfer_out: boolean; transfer_cancel: boolean; dns: boolean; registrar_auto_renew: boolean; [k: string]: boolean;
};
export type DomainDetail = DomainRow & {
  nameservers: string[]; contacts: { role: string; name: string; organization: string | null; email: string; country_code: string }[];
  dns_zone: { id: string; status: string } | null; registrar_connected: boolean; can_manage: boolean;
  capabilities?: DomainCapabilities; dnssec?: boolean; transfer?: { state: string | null; message: string | null; started_at: string | null } | null; transfer_out_authorized_at?: string | null;
  transfer_out_blocked?: string | null; renewal?: { allowed: boolean; max_years: number }; pending_changes?: string[]; needs_attention?: boolean; last_synced_at?: string | null;
};
export type DomainOperation = { id: string; action: string; label?: string; status: string; message?: string | null; created_at: string; finished_at: string | null };

export type DnsZone = { id: string; name: string; status: string; domain_id: string | null; record_count: number };
export type DnsRecord = { id: string; type: string; name: string; content: string; ttl: number; priority: number | null };
export type DnsRecords = { zone: { id: string; name: string; status: string }; records: DnsRecord[]; can_manage: boolean };

export type MailDomain = {
  id: string; domain: string; service_id: string; service_status: string; dns: { spf: string; dkim: string; dmarc: string };
  mailboxes: number; quota_mb: number; used_mb: number | null;
};
export type Mailbox = { id: string; address: string; quota_mb: number; status: string };

export type InvoiceRow = {
  id: string; number: string; status: string; currency: string; total_minor: number; balance_minor: number;
  issued_at: string | null; due_at: string | null; paid_at: string | null;
};
export type InvoiceDetail = InvoiceRow & {
  subtotal_minor: number; tax_minor: number;
  lines: { description: string; service_id: string | null; quantity: string; period_start: string | null; period_end: string | null; unit_amount_minor: number; tax_rate_percent: string | null; tax_minor: number; total_minor: number }[];
  payments: { id: string; method: string | null; status: string; at: string; amount_minor: number }[];
  issuer: { legal_name: string; tax_number: string | null; address: Record<string, string> | null } | null;
  billing_address: Record<string, string> | null;
  payment_methods: (PaymentMethod & { driver?: string; test_mode?: boolean; balance_minor?: number | null })[]; order_id: string | null;
  kind?: string; period_start?: string | null; period_end?: string | null; credited_minor?: number;
  tax_breakdown?: { name: string; rate_percent: string; inclusive: boolean; taxable_minor: number; tax_minor: number }[];
  credit_notes?: { id: string; number: string; reason: string; total_minor: number; issued_at: string; applied_to: string }[];
  open_payment?: { id: string; method: string; reference: string; reported: boolean; instructions: string | null } | null;
  can_manage?: boolean;
};
export type PaymentMethod = { code: string; name: string };
export type PaymentRow = { id: string; status: string; gateway: string; method: string | null; reference: string | null; amount_minor: number; currency: string; created_at: string; verified_at: string | null; failure_reason: string | null; invoices: Record<string, string> };
export type WalletEntry = { id: string; type: string; description: string; currency: string; amount_minor: number; at: string };
export type WalletBalance = { currency: string; balance_minor: number; status: string };
export type SubscriptionRow = {
  id: string; service_id: string; name: string; product: string; type: ServiceType; plan: string; status: string; service_status: string; cycle: string;
  currency: string; amount_minor: number; auto_renew: boolean; current_period_end: string | null; next_due_at: string | null; cancel_at: string | null;
};

export type BillingSummary = {
  outstanding: Money[]; overdue_count: number; upcoming: InvoiceRow[]; wallets: WalletBalance[]; payment_methods: PaymentMethod[];
  next_renewals: { subscription_id: string; service_id: string; name: string; next_due_at: string; amount_minor: number; currency: string; cycle: string }[];
};
export type Spending = {
  months: number;
  series: { currency: string; points: { month: string; amount_minor: number }[] }[];
  by_type: { currency: string; types: { type: string; amount_minor: number }[] }[];
};

export type TicketRow = { id: string; number: string; subject: string; status: string; priority: string; department: string; service_id: string | null; created_at: string; last_activity_at: string };
export type TicketFile = { id: string; name: string; size: number; available: boolean };
export type TicketDetail = TicketRow & {
  service: { id: string; name: string } | null; first_response_due_at: string | null; resolution_due_at: string | null; can_reply: boolean; category: string | null;
  messages: { id: string; body: string; at: string; from_staff: boolean; author: string; files: TicketFile[] }[];
  history: { event: string; at: string | null; data: Record<string, unknown> | null }[];
  survey: { open: boolean; rating: number | null } | null;
};
export type Department = { id: string; slug: string; name: string; categories?: { id: string; name: string }[] };

export type Dashboard = {
  organization: { id: string; name: string; role: string };
  services: { active: number; total: number; by_status: Record<string, number>; by_type: Record<string, number> } | null;
  servers: ServiceRow[] | null;
  domain_alerts: { id: string; fqdn: string; status: string; auto_renew: boolean; expires_at: string | null; days_to_expiry: number | null }[] | null;
  email: { domains: number; mailboxes: number; quota_mb: number; used_mb: number | null } | null;
  billing: {
    outstanding: Money[];
    upcoming_invoices: { id: string; number: string; currency: string; balance_minor: number; due_at: string | null; overdue: boolean }[];
    recent_transactions: { id: string; status: string; method: string | null; currency: string; amount_minor: number; at: string }[];
    wallets: { currency: string; balance_minor: number }[];
  } | null;
  support: { open: number; awaiting_you: number; recent: { id: string; number: string; subject: string; status: string; priority: string; updated_at: string }[] } | null;
  notifications: { unread: number; latest: { id: string; title: string | null; read: boolean; at: string }[] };
  permissions: string[];
};

export type Pagination = { page: number; per_page: number; total: number; last_page: number };

export type DomainContacts = {
  contacts: { role: string; name: string; organization: string | null; email: string; phone: string; line1: string; city: string; region: string | null; postal_code: string; country_code: string }[];
  pending_change: boolean; editable_roles: string[];
};
