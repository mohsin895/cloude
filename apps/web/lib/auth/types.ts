/* Shapes returned by the Laravel identity API (/api/v1/auth, /staff, /organizations). */

export type Problem = {
  type?: string;
  title?: string;
  status: number;
  code: string;
  detail: string;
  errors?: Record<string, string[]>;
  retry_after_seconds?: number;
  /** Extra members some errors carry (cart issues, new checkout totals). */
  issues?: { code: string; message: string }[] | string[];
  totals?: Record<string, number | boolean>;
};

export type AuthTokens = { token: string; token_type: "Bearer"; expires_at: string | null; abilities: string[]; session_id: number; device_trusted?: boolean };

export type LoginResult = { mfa_required: true; challenge_token: string } | { mfa_required: false; auth: AuthTokens; mfa_enrollment_required?: boolean; created?: boolean };

export type Me = {
  id: string; name: string; email: string; email_verified: boolean; phone: string | null; country_code: string | null;
  locale: string; timezone: string | null; mfa_enabled: boolean; created_at: string | null;
  organizations?: { id: string; name: string; slug: string; default_currency: string; role_id: string }[];
};

export type StaffMe = { id: string; name: string; email: string; timezone: string | null; mfa_enabled: boolean; roles: string[]; permissions: string[] };

export type MfaStatus = { enabled: boolean; pending_setup: boolean; recovery_codes_remaining: number; required: boolean };

export type Session = {
  id: number; label: string; device_id: string | null; browser: string | null; platform: string | null; ip_address: string | null;
  auth_method: string | null; mfa_verified: boolean; current: boolean; created_at: string | null; last_used_at: string | null; expires_at: string | null;
};

export type Device = {
  id: string; label: string; browser: string | null; platform: string | null; last_ip: string | null; current: boolean; active_sessions: number;
  trusted: boolean; trusted_until: string | null; first_seen_at: string; last_seen_at: string;
};

export type LoginHistoryEntry = { id: string; succeeded: boolean; reason: string | null; ip: string; device: string; at: string };
export type SecurityEventEntry = { type: string; severity: "info" | "warning" | "critical"; ip: string | null; at: string };
export type NotificationEntry = { id: string; type: string; title: string; read: boolean; at: string };

export type SocialAccounts = {
  has_password: boolean;
  available: { id: string; name: string }[];
  linked: { id: string; provider: string; email: string | null; display_name: string | null; linked_at: string; last_used_at: string | null }[];
};

export type OrgSummary = { id: string; name: string; slug: string; status: string; default_currency: string; role: OrgRole };
export type OrgRole = "owner" | "admin" | "billing" | "technical";
export type OrgDetail = OrgSummary & {
  legal_name: string | null; tax_id: string | null; country_code: string | null; timezone: string | null; kyc_status: string;
  owner_id: string; member_count: number; permissions: string[]; created_at: string;
};
export type OrgMember = { id: string; user_id: string; name: string; email: string; role: OrgRole; mfa_enabled: boolean; you: boolean; can_manage: boolean; joined_at: string };
export type OrgInvitation = { id: string; email: string; role: OrgRole; expired: boolean; expires_at: string; send_count: number; last_sent_at: string | null };
export type OrgApiToken = { id: number; name: string; environment: "live" | "sandbox"; rate_limit_per_minute: number | null; ip_allowlist: string[]; last_ip: string | null; scopes: string[]; created_by: string | null; last_used_at: string | null; expires_at: string | null; expired: boolean; created_at: string };
export type OrgRoleCatalog = { permissions: Record<string, string>; roles: { slug: OrgRole; permissions: string[]; assignable: boolean }[] };
export type InvitationPreview = { state: "open" | "accepted" | "revoked" | "expired"; organization: string; invited_by: string | null; role: OrgRole; email_hint: string; account_exists: boolean; expires_at: string };

export type StaffRecord = {
  id: string; name: string; email: string; status: "active" | "suspended"; mfa_enabled: boolean; password_set: boolean;
  roles: { id: string; slug: string; name: string }[]; allowed_ips: string[]; locked: boolean; last_login_at: string | null; created_at: string | null;
};
export type StaffRole = { id: string; slug: string; name: string; description: string | null; is_system: boolean; permissions: string[]; staff_count: number };
export type Permission = { id: string; name: string; module: string; description: string | null };
export type ActivityEntry = {
  id: string; event: string; staff_id: string | null; staff_name: string | null; subject_type: string | null; subject_id: string | null;
  old_values: Record<string, unknown> | null; new_values: Record<string, unknown> | null; context: Record<string, unknown> | null; ip: string | null; at: string;
};
export type IpBlockEntry = { id: string; cidr: string; reason: string; automatic: boolean; expires_at: string | null; created_at: string };
export type Paginated = { pagination?: { page: number; per_page: number; total: number; last_page: number } };
