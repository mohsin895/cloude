/* Phase 10 types: servers, operations and what the order wizard offers. Status is what the provider last confirmed. */

export type ServerStatus = "pending" | "provisioning" | "active" | "rescue" | "reinstalling" | "resizing" | "suspended" | "terminating" | "terminated" | "failed";

export const SERVER_STATUS: Record<string, string> = {
  pending: "Waiting", provisioning: "Setting up", active: "Active", rescue: "Rescue mode", reinstalling: "Reinstalling", resizing: "Resizing", suspended: "Suspended",
  terminating: "Shutting down for good", terminated: "Terminated", failed: "Setup failed",
};

export type ServerAction =
  | "start" | "stop" | "force_stop" | "reboot" | "hard_reboot" | "reinstall" | "rescue_on" | "rescue_off" | "snapshot_create" | "snapshot_delete" | "snapshot_restore"
  | "backup_create" | "backup_delete" | "backup_restore" | "auto_backup_on" | "auto_backup_off" | "firewall" | "rdns" | "resize" | "suspend" | "unsuspend" | "terminate" | "gpu_attach" | "gpu_detach";

export type IpAddress = { address: string; version: 4 | 6; primary: boolean; rdns: string | null };

export type Server = {
  id: string; service_id: string | null; hostname: string; kind: "vps" | "vds" | "gpu" | "dedicated"; status: ServerStatus; status_message: string | null; managed: boolean;
  power_state: "running" | "stopped" | "unknown"; vcpu: number | null; ram_mb: number | null; disk_gb: number | null; bandwidth_limit_gb: number | null;
  os: { name: string; family: string; kind: string } | null; ip_addresses: IpAddress[];
  gpu: { model: string; vendor: string; vram_gb: number; count: number }[]; gpu_driver: { driver: string | null; cuda: string | null } | null;
  actions: ServerAction[]; features: string[]; console_available: boolean; root_password_pending: boolean;
  open_operation: { id: string; action: string; label: string; status: string } | null;
  agent: { connected: boolean; last_seen_at: string | null; enabled?: boolean };
  bandwidth: { limit_gb: number | null; month: string | null; in_bytes: number | null; out_bytes: number | null };
  synced_at: string | null; created_at: string; can_manage?: boolean;
  // staff only
  organization_id?: string; provider_account_id?: string; provider_ref?: string | null; provider_node?: string | null; compute_profile_id?: string | null; confirmed_at?: string | null;
};

export type ComputeOperation = {
  id: string; server_id: string | null; action: string; label: string; status: "queued" | "running" | "waiting" | "retrying" | "succeeded" | "failed" | "dead" | "cancelled";
  attempts: number; created_at: string; finished_at: string | null; next_attempt_at: string | null; error: string | null;
  stage?: string; polls?: number; max_attempts?: number; error_kind?: string | null; params?: Record<string, unknown>; result?: Record<string, unknown> | null;
  provider_account_id?: string | null; requested_by?: string | null; request_ip?: string | null; deadline_at?: string | null;
};

export type ServerEvent = { id: string; type: string; from: string | null; to: string | null; at: string; actor: string };

export type ImageRow = { id: string; name: string; status: string; size_gb: number | null; created_at: string | null; automatic?: boolean };

export type FirewallRule = { protocol: "tcp" | "udp" | "icmp"; port: string | null; cidrs: string[]; description: string | null };

export type SshKey = { id: string; name: string; fingerprint: string; algorithm: string; created_at?: string };

export type OsTemplate = { id: string; name: string; family: string; version: string | null; kind: "base" | "gpu_driver" | string; driver_version: string | null; cuda_version: string | null; gpu_vendor: string | null; min_disk_gb: number | null };

export type PlanOptions = {
  kind: "vps" | "vds" | "gpu"; specs: { vcpu: number | null; ram_mb: number | null; disk_gb: number | null; bandwidth_gb: number | null };
  gpu: { model: string; vendor: string; vram_gb: number; count: number } | null; os_templates: OsTemplate[]; ssh_keys?: SshKey[];
};

export type MetricSample = { sampled_at: string; source: string; cpu_pct: number | null; mem_used_mb: number | null; mem_total_mb: number | null; disk_used_gb: number | null; net_in_bytes: number | null; net_out_bytes: number | null };
export type GpuSample = { gpu_index: number; sampled_at: string; utilization_pct: number; vram_used_mb: number | null; vram_total_mb: number | null; temperature_c: number | null; power_w: number | null };

export const ACTION_TEXT: Record<string, { label: string; confirm?: string }> = {
  start: { label: "Start" },
  stop: { label: "Shut down", confirm: "Shut the server down? Running programs are asked to stop first." },
  force_stop: { label: "Power off", confirm: "Cut the power? Unsaved data may be lost. Use Shut down if the server still responds." },
  reboot: { label: "Reboot", confirm: "Reboot the server? It is offline for a short while." },
  hard_reboot: { label: "Hard reset", confirm: "Hard reset the server? This is like pressing the reset button and can lose unsaved data." },
  rescue_on: { label: "Enable rescue mode", confirm: "Boot into rescue mode? The server restarts into a temporary system. A one-time password is shown afterwards." },
  rescue_off: { label: "Leave rescue mode", confirm: "Leave rescue mode and boot from your disk again?" },
  auto_backup_on: { label: "Turn on automatic backups" }, auto_backup_off: { label: "Turn off automatic backups", confirm: "Turn off automatic backups? Existing backups may be removed by the provider." },
};
