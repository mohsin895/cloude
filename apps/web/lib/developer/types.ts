import type { Pagination } from "@/lib/mgmt/types";

export type { Pagination };
export type DevOverview = { keys: { live: number; sandbox: number }; oauth_apps: number; webhook_endpoints: number; requests_24h: number; errors_24h: number; rate_limited_24h: number; sandbox_enabled: boolean; oauth_enabled: boolean; default_rate_limit: number };
export type OauthClient = { id: string; name: string; description: string | null; client_id: string; confidential: boolean; redirect_uris: string[]; scopes: string[]; revoked: boolean; created_at: string | null; active_tokens: number };
export type WebhookEndpoint = { id: string; url: string; description: string | null; events: string[]; enabled: boolean; disabled_reason: string | null; consecutive_failures: number; last_success_at: string | null; last_failure_at: string | null; created_at: string | null };
export type WebhookDelivery = { id: string; event_type: string; event_id: string; status: string; attempts: number; last_status_code: number | null; last_error: string | null; last_duration_ms: number | null; next_attempt_at: string | null; delivered_at: string | null; created_at: string | null };
export type Usage = { days: number; total: number; errors: number; rate_limited: number; daily: { day: string; requests: number; errors: number; client_errors: number; rate_limited: number; avg_ms: number }[]; top_routes: { method: string; route: string; requests: number; errors: number; avg_ms: number }[]; keys: { name: string; kind: string; environment: string; requests: number; last_used: string | null }[] };
export type ApiLog = { id: number; time: string | null; method: string; route: string; status: number; duration_ms: number; ip: string | null; user_agent: string | null; kind: string; environment: string; error_code: string | null; token_id: number | null };
export type Catalog = {
  base_url: string; sandbox_base_url: string; version: string;
  authentication: { api_key: string; oauth: string; sandbox: string };
  scopes: { scope: string; description: string }[];
  rate_limits: { default_per_minute: number; max_per_minute: number; headers: string[] };
  errors: string;
  endpoints: { method: string; path: string; name: string }[];
  webhooks: { signature: string; headers: string[]; retries: string; events: { type: string; description: string }[] };
  examples: { id: string; title: string; language: string; code: string }[];
};
export type ConsentInfo = { name: string; description: string | null; organization: string; redirect_uris: string[]; scopes: { scope: string; description: string; held: boolean }[] };
