/* Phase 09 hosting dashboard types. Status is what the control panel last confirmed. */

export type HostingCaps = Record<"provision" | "suspend" | "terminate" | "change_package" | "set_limits" | "password" | "sso" | "usage" | "databases" | "ftp" | "dns" | "ssl_install" | "autossl" | "backups" | "reseller", boolean>;

export type HostingAccount = {
  id: string; service_id: string | null; status: "unmanaged" | "pending" | "provisioning" | "active" | "suspended" | "terminated" | "failed" | "migrating";
  panel: "cpanel" | "plesk" | "directadmin" | null; managed: boolean; username: string; primary_domain: string; package: string | null; is_reseller: boolean;
  status_message: string | null;
  server: { name: string; hostname: string; ip: string | null; nameservers: string[]; panel_url: string | null; id?: string; status?: string } | null;
  limits: Record<string, number | null> | null;
  usage: { disk_mb?: number | null; disk_limit_mb?: number | null; bandwidth_mb?: number | null; bandwidth_limit_mb?: number | null; databases?: number | null; ftp_accounts?: number | null; email_accounts?: number | null } | null;
  usage_synced_at: string | null; panel_confirmed_at: string | null; capabilities: HostingCaps; pending_operations: number; sub_accounts: number | null;
  can_manage?: boolean; organization?: string | { id: string; name: string } | null;
};

export type HostingOperation = {
  id: string; action: string; label: string; status: "queued" | "running" | "succeeded" | "failed" | "retrying" | "dead" | "cancelled"; attempts: number; summary: string | null;
  created_at: string; finished_at: string | null; next_attempt_at: string | null; error: string | null;
  error_kind?: string | null; max_attempts?: number; params?: Record<string, unknown>; result?: Record<string, unknown> | null; server?: string; account?: string | null; hosting_account_id?: string | null;
};

export type DnsRecord = { id: string; type: string; name: string; value: string; ttl: number | null; priority: number | null };

export const PANEL_LABEL: Record<string, string> = { cpanel: "cPanel", plesk: "Plesk", directadmin: "DirectAdmin" };

export const HOSTING_STATUS: Record<string, string> = {
  unmanaged: "Not on a panel", pending: "Checking", provisioning: "Setting up", active: "Active", suspended: "Suspended", terminated: "Terminated", failed: "Setup failed", migrating: "Moving",
};
