/* Shapes returned by the business-email API (customer and staff). Passwords never appear in any of them. */

export type DnsState = { spf: string; dkim: string; dmarc: string; mx: string };
export type DomainRow = {
  id: string; domain: string; service_id: string; status: string; ownership: string; provider_state: string; dns_status: DnsState; mx_mode: "hosted" | "external";
  mailboxes: number; quota_mb: number; used_mb: number;
};
export type Entitlements = {
  package: { name: string; mailboxes: number; domains: number; storage_pool_mb: number; default_quota_mb: number; max_quota_mb: number; send_limit_per_hour: number; features: Record<string, boolean> } | null;
  usage: { domains: number; mailboxes: number; allocated_mb: number; used_bytes: number };
};
export type EmailService = { id: string; label: string | null; status: string; package_name: string; domains_list: DomainRow[] } & Entitlements;
export type DnsRecord = { key: string; purpose: string; type: string; name: string; content: string; priority: number | null; ttl: number; required: boolean; why: string };
export type DnsCheck = { status: "ok" | "missing" | "invalid" | "unknown" | "external"; detail?: string; found?: string[] };
export type SetupStep = { key: string; title: string; status: string; records: DnsRecord[]; help?: string; client?: ClientSettings | null };
export type ClientSettings = {
  username: string;
  imap: { host: string; port: number; security: string; authentication: string }; pop3: { host: string; port: number; security: string; authentication: string };
  smtp: { host: string; port: number; security: string; authentication: string; alternative: { port: number; security: string } }; webmail: string | null; notes: string[];
};
export type MailboxRow = {
  id: string; address: string; local_part: string; name: string | null; status: string; quota_mb: number; used_mb: number | null; used_percent: number | null; messages: number | null;
  usage_synced_at: string | null; error: string | null; password_changed_at: string | null; must_change_password: boolean; pending: string[];
};
export type MailOp = { id: string; action: string; label: string; subject: string | null; status: string; message: string | null; created_at: string; finished_at: string | null };
export type DomainDetail = DomainRow & {
  verification: { status: string; verified_at: string | null; record: DnsRecord | null };
  dns: { records: DnsRecord[]; observed: Record<string, DnsCheck>; checked_at: string | null; hosted_by_us: boolean; previous_mx_saved: boolean };
  dmarc: { policy: string; report_address: string | null };
  spam: { spam_level: "relaxed" | "balanced" | "strict"; phishing_protection: boolean; tag_score: number; reject_score: number; allow_senders: string[]; block_senders: string[] };
  steps: SetupStep[]; client: ClientSettings | null; mailboxes_list: MailboxRow[];
  platform: { managed: boolean; state: string; error: string | null; synced_at: string | null; quarantine_count: number | null };
  entitlements: Entitlements; pending: number; can_manage: boolean;
};
export type MigrationRow = { id: string; source_host: string; source_port: number; source_user: string; encryption: string; interval_minutes: number; delete_from_source: boolean; status: string; last_run_at: string | null; last_message: string | null };
export type MailboxDetail = MailboxRow & { domain: { id: string; domain: string }; client: ClientSettings | null; migrations: MigrationRow[]; operations: MailOp[] };
export type QuarantineItem = { id: string; from: string; subject: string; score: number; created_at: string | null };

export const STEP_LABEL: Record<string, string> = { done: "Done", todo: "To do", blocked: "Waiting", optional: "Optional", info: "Info", missing: "Not found", invalid: "Needs fixing", unknown: "Could not check", external: "Elsewhere" };
