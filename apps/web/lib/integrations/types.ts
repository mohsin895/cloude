import type { Pagination } from "@/lib/mgmt/types";

export type { Pagination };
export type NativeStatus = { configured: number; enabled: number; healthy: boolean | null; checked_at: string | null; detail: string | null };
export type Provider = {
  id: string; slug: string; name: string; category: string; category_label: string; description: string | null; website: string | null; docs_url: string | null; auth_style: string;
  fields: { key: string; label: string; secret: boolean; required: boolean }[]; base_url: string | null; versions: { version: string; status: string; note?: string }[]; default_version: string | null;
  health: { method: string; path: string; expect: string } | null; capabilities: string[]; probes: string[]; webhook: Record<string, unknown> | null; linked: { module: string; path: string; note: string } | null;
  native_status: NativeStatus | null; enabled: boolean; is_custom: boolean; connections: number; testable: boolean;
};
export type Connection = {
  id: string; provider: { slug: string; name: string; category: string }; label: string; environment: "sandbox" | "production"; api_version: string | null; version_status: string | null; enabled: boolean;
  status: "untested" | "healthy" | "degraded" | "down"; last_tested_at: string | null; last_test_ok: boolean | null; last_test_message: string | null; last_test_ms: number | null; consecutive_failures: number;
  capabilities_detected: Record<string, boolean> | null; created_at: string | null;
  base_url?: string | null; credentials?: { key: string; label: string; secret: boolean; set: boolean }[]; credentials_updated_at?: string | null; inbound_url?: string; can_enable_production?: boolean;
  health?: { checks: number; ok: number; uptime_percent: number | null; avg_ms: number | null }; checks?: { ok: boolean; status_code: number | null; latency_ms: number | null; message: string | null; checked_at: string | null }[];
};
export type Overview = {
  connections: { total: number; enabled: number; healthy: number; degraded: number; down: number; untested: number }; open_alerts: number;
  webhooks: { retrying: number; failed: number; pending: number; delivered: number; platform_endpoints: number; customer_endpoints: number };
  categories: { key: string; label: string; providers: number; native: number; connections: number; enabled: number; down: number; degraded: number }[]; errors_24h: number; interval_minutes: number;
};
export type LogRow = { id: string; connection_id: string | null; connection: string | null; provider: string | null; direction: string; event: string; level: string; status_code: number | null; duration_ms: number | null; message: string; context: Record<string, unknown> | null; created_at: string };
export type AlertRow = { id: string; kind: string; severity: string; status: string; message: string; connection_id: string | null; connection: string | null; opened_at: string; acknowledged_at: string | null; resolved_at: string | null };
export type PlatformEndpoint = { id: string; url: string; description: string | null; events: string[]; enabled: boolean; disabled_reason: string | null; consecutive_failures: number; last_success_at: string | null; last_failure_at: string | null };
export type QueueRow = { id: string; event_type: string; event_id: string; status: string; attempts: number; next_attempt_at: string | null; last_status_code: number | null; last_error: string | null; host: string | null; endpoint_id: string; organization: string; updated_at: string };
export type DevUsage = { days: number; total: number; errors: number; rate_limited: number; sandbox_requests: number; oauth_requests: number; daily: { day: string; requests: number; errors: number; rate_limited: number }[]; top_organizations: { organization: string; requests: number; rate_limited: number; errors: number }[]; oauth_apps: number; customer_webhook_endpoints: number };
