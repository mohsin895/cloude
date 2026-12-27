import type { ComputeOperation, Server } from "./types";

export type StaffAccount = {
  id: string; label: string; adapter: string; provider: string | null; type: string | null; endpoint: string | null; status: string; verify_tls: boolean; requests_per_minute: number;
  settings: Record<string, unknown>; credentials_set: string[]; last_check_ok: boolean | null; last_health_at: string | null; last_health_message: string | null; rate_limited_until: string | null;
  features: string[]; servers: number; gpu: number;
};
export type StaffServer = Server & { organization_id: string; provider_account_id: string | null; provider_ref: string | null; provider_node: string | null; compute_profile_id: string | null; confirmed_at: string | null };
export type StaffOperation = ComputeOperation & {
  hostname?: string | null; stage?: string | null; polls?: number; max_attempts?: number; error_kind?: string | null; params?: Record<string, unknown>; result?: Record<string, unknown>;
  provider_account_id?: string | null; requested_by?: string | null; request_ip?: string | null; deadline_at?: string | null;
};
export type Profile = { id: string; plan_id: string; plan?: string; provider_account_id: string; account?: string; location_id: string | null; kind: string; spec: string | Record<string, unknown>; active: boolean | number };
export type GpuModel = { id: string; slug: string; vendor: string; name: string; memory_gb: number; active: boolean };
export type GpuDevice = { id: string; provider_account_id: string; node: string; device_ref: string; status: string; notes: string | null; server_id: string | null; hostname: string | null; model: string; vendor: string; memory_gb: number };
export type GpuStock = { model_id: string; model: string; vendor: string; vram_gb: number; total?: number; free?: number; allocated?: number; [k: string]: unknown };
export type StaffImage = { id: string; provider_account_id: string; name: string; family: string; kind: string; version: string | null; provider_ref: string; driver_version: string | null; cuda_version: string | null; active: boolean; min_disk_gb: number | null };

export const ADAPTER_LABEL: Record<string, string> = { proxmox: "Proxmox VE", hetzner_cloud: "Hetzner Cloud", hetzner_robot: "Hetzner Robot (dedicated)", solusvm: "SolusVM 2", virtualizor: "Virtualizor" };
export const CREDENTIAL_FIELDS: Record<string, string> = { proxmox: "token_id, token_secret", hetzner_cloud: "api_token", hetzner_robot: "username, password", solusvm: "api_token", virtualizor: "api_key, api_pass" };
