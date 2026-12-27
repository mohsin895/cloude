export type MailAccount = {
  id: string; label: string; adapter: string; provider: string | null; endpoint: string | null; status: string; verify_tls: boolean; requests_per_minute: number; credentials_set: string[];
  settings: Record<string, unknown>; last_check_ok: boolean | null; last_health_at: string | null; last_health_message: string | null; features: string[];
  domains?: number; services?: number; webhook_configured?: boolean; messages_24h?: number;
};
export type SendingDomain = { id: string; domain: string; dkim: { host: string | null; value: string | null; verified: boolean }; return_path: { host: string | null; value: string | null; verified: boolean }; checked_at: string | null; last_error: string | null };
export type EmailOverview = {
  mailbox_accounts: { total: number; healthy: number }; transactional_accounts: { total: number; healthy: number }; domains: Record<string, number>; provider_states: Record<string, number>;
  mailboxes: Record<string, number>; operations: Record<string, number>; transactional_24h: Record<string, number>; suppressions: number;
  queue: { label: string; queue_size: number; deferred: number; quarantined: number; captured_at: string }[];
};
export type StaffPackage = {
  id: string; name: string; plan_id: string | null; plan_name: string | null; mailboxes_included: number; domains_included: number; storage_per_mailbox_mb: number; max_mailbox_quota_mb: number;
  storage_pool_mb: number; send_limit_per_hour: number; features: Record<string, boolean> | null; active: boolean; services: number;
};
export type StaffMailDomain = {
  id: string; domain: string; organization_id: string; organization_name: string | null; service_id: string; status: string; ownership: string; provider_state: string; account: string | null;
  dns_status: { spf: string; dkim: string; dmarc: string; mx: string }; dns_checked_at: string | null; provider_synced_at: string | null; queue_size: number | null; quarantine_count: number | null; mailboxes: number;
};
export type StaffMailbox = { id: string; address: string; status: string; quota_mb: number; used_mb: number | null; usage_synced_at: string | null; error: string | null; password_changed_at: string | null; domain_id?: string };
export type StaffMailOp = {
  id: string; mail_domain_id: string | null; mailbox_id: string | null; subject: string | null; action: string; status: string; phase: string | null; attempts: number; polls: number; error: string | null;
  error_kind: string | null; next_attempt_at: string | null; created_at: string; finished_at: string | null;
};
export type TxMessage = { id: string; category: string; to_address: string; subject: string; status: string; detail: string | null; created_at: string; accepted_at: string | null; delivered_at: string | null; account: string | null };
export type TxEvent = { id: string; event: string; recipient: string | null; hard: boolean | null; detail: string | null; status: string; occurred_at: string | null; created_at: string; account: string };
export type Suppression = { id: string; address: string; reason: string; detail: string | null; created_at: string };
export const MAIL_ADAPTER: Record<string, string> = { mailcow: "Mailcow", postmark: "Postmark", smtp: "SMTP relay" };
export const MAIL_ACTION: Record<string, string> = {
  domain_create: "Set up domain", domain_delete: "Remove domain", domain_sync: "Refresh domain", mailbox_create: "Create mailbox", mailbox_suspend: "Suspend mailbox", mailbox_unsuspend: "Reactivate mailbox",
  mailbox_password: "Change password", mailbox_quota: "Change storage", mailbox_delete: "Delete mailbox", mailbox_sync: "Refresh mailbox", spam_apply: "Apply spam settings", migration_create: "Start migration", migration_delete: "Remove migration",
};
export const MAIL_FEATURE: Record<string, string> = {
  domains: "Domains", mailboxes: "Mailboxes", quota: "Storage quotas", password: "Passwords", suspend: "Suspend", spam: "Spam filter", dkim: "DKIM", migration: "Migration", quarantine: "Quarantine list", queue: "Queue stats", webhooks: "Webhooks", send: "Send", domains_verify: "Sending domains",
};
