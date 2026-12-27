/** Shapes returned by the staff payment APIs (money is a decimal string at the currency's scale, never a float). */
export type CredentialStatus = Record<string, { label: string; required: boolean; set: boolean }>;

export type GatewayHealth = { status: "unknown" | "ok" | "degraded" | "down"; checked_at: string | null; detail: string | null; failures: number };

export type StaffGateway = {
  code: string; name: string; driver: string; description: string | null; instructions: string | null; enabled: boolean; test_mode: boolean; mode: "sandbox" | "live";
  currencies: string[]; payment_window_hours: number; sort: number | null; ready: boolean; online: boolean;
  credential_fields: { sandbox: CredentialStatus; live: CredentialStatus }; supported_currencies: string[]; refunds_by_api: boolean; signs_notifications: boolean | null;
  notification_url: string | null; health: GatewayHealth; integration_verified_at: string | null; live_enabled_at: string | null; live_allowed_here: boolean;
};

export type StaffPaymentRow = {
  id: string; reference: string; status: string; gateway: string | null; gateway_name: string | null; method: string; amount: string; currency: string; livemode: boolean; needs_review: boolean;
  review_reason: string | null; provider_status: string | null; gateway_txn_id: string | null; organization: string | null; order_number: string | null; invoice_number: string | null;
  created_at: string; verified_at: string | null; provider_checked_at: string | null;
};

export type StaffPaymentDetail = {
  payment: StaffPaymentRow & { organization_id: string; order_id: string | null; invoice_id: string | null; provider_ids: Record<string, string>; verification_method: string | null; failure_reason: string | null; raw: Record<string, unknown> | null; attempt: number; reconcile_attempts: number; refundable: string };
  gateway: { code: string; name: string; driver: string; test_mode: boolean; health_status: string; online: boolean; refunds_by_api: boolean };
  events: { id: string; event_id: string; type: string | null; signature_valid: boolean; received_at: string; processed_at: string | null; error: string | null }[];
  refunds: { id: string; status: string; amount: string; currency: string; destination: string; reason: string; gateway_status: string | null; gateway_ref: string | null; failure_reason: string | null; needs_review: boolean; attempts: number; created_at: string | null; processed_at: string | null }[];
};

export type StaffPaymentEvent = { id: string; event_id: string; type: string | null; gateway: string; signature_valid: boolean; payment_id: string | null; reference: string | null; received_at: string; processed_at: string | null; error: string | null };
