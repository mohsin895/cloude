export type Registrar = {
  id: string; label: string; adapter: string; provider: string | null; endpoint: string | null; status: string; verify_tls: boolean; requests_per_minute: number; credentials_set: string[]; webhook_configured: boolean;
  last_check_ok: boolean | null; last_health_at: string | null; last_health_message: string | null; rate_limited_until: string | null; features: string[]; tlds: number; domains: number;
};
export type StaffTld = {
  id: string; tld: string; active: boolean; manual: boolean; registrar_account_id: string | null; registrar: string | null; privacy_available: boolean; dnssec_supported: boolean; lock_supported: boolean;
  requires_extended_attributes: boolean; min_years: number; max_years: number; domains: number;
};
export type StaffDomain = {
  id: string; fqdn: string; organization_id: string; organization_name: string | null; status: string; expires_at: string | null; registered_at: string | null; auto_renew: boolean; locked: boolean; privacy: boolean; dnssec: boolean;
  registrar_account_id: string | null; registrar: string | null; registrar_state: string | null; registrar_synced_at: string | null; sync_error: string | null; transfer_state: string | null;
};
export type DomainOp = {
  id: string; domain_id: string | null; fqdn: string; action: string; status: string; phase: string | null; attempts: number; polls: number; error: string | null; error_kind: string | null;
  next_attempt_at: string | null; created_at: string; finished_at: string | null; registrar_ref: string | null;
};
export type Overview = { domains: Record<string, number>; expiring_30d: number; operations_attention: number; operations_open: number; with_sync_error: number; unrouted_tlds: number };
export type WebhookEvent = { id: string; event: string | null; fqdn: string | null; status: string; note: string | null; created_at: string };

export const ACTION_LABEL: Record<string, string> = {
  register: "Register", transfer_in: "Transfer in", renew: "Renew", set_nameservers: "Name servers", set_lock: "Transfer lock", set_privacy: "WHOIS privacy", set_auto_renew: "Auto-renew", set_dnssec: "DNSSEC",
  authorize_transfer_out: "Transfer-out code", cancel_transfer: "Cancel transfer", update_contacts: "Registrant change", dns_publish: "Publish DNS", sync: "Sync from registrar",
};
export const ADAPTER_LABEL: Record<string, string> = { dnsimple: "DNSimple" };
export const FEATURE_LABEL: Record<string, string> = {
  check: "Availability", prices: "Prices", register: "Register", transfer_in: "Transfer in", transfer_status: "Transfer status", transfer_cancel: "Cancel transfer", renew: "Renew", nameservers: "Name servers", auto_renew: "Auto-renew",
  privacy: "WHOIS privacy", lock: "Transfer lock", dnssec: "DNSSEC", auth_code_email: "Transfer-out code (emailed)", dns: "DNS records", webhooks: "Webhooks", contacts_create: "Create contacts",
};
