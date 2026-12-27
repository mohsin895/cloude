import { formatMinor, type Currency } from "@nelsis/ui";

export function money(minor: number | null | undefined, currency: string): string {
  if (minor == null) return "—";
  return currency === "BDT" || currency === "USD" ? formatMinor(minor, currency as Currency) : `${currency} ${(minor / 100).toFixed(2)}`;
}

export function megabytes(mb: number | null | undefined): string {
  if (mb == null) return "—";
  if (mb >= 1024 * 1024) return `${(mb / 1024 / 1024).toFixed(1)} TB`;
  if (mb >= 1024) return `${(mb / 1024).toFixed(mb >= 10240 ? 0 : 1)} GB`;
  return `${Math.round(mb)} MB`;
}

export const TYPE_LABEL: Record<string, string> = {
  hosting: "Hosting", vps: "VPS", vds: "VDS", gpu: "GPU server", dedicated: "Dedicated server", email: "Business email",
  domain: "Domain", ssl: "SSL certificate", backup: "Backup", cdn: "CDN", custom: "Custom",
};

export const CYCLE_LABEL: Record<string, string> = {
  hourly: "Hourly", monthly: "Monthly", quarterly: "Quarterly", semiannual: "Every 6 months", annual: "Yearly", biennial: "Every 2 years", triennial: "Every 3 years",
};

type Tone = "neutral" | "primary" | "success" | "warning" | "danger" | "info" | "outline";

/** Status → badge tone and label. Always shown as text, never colour alone. */
const STATUS: Record<string, [Tone, string]> = {
  active: ["success", "Active"], running: ["success", "Running"], stopped: ["neutral", "Stopped"], unknown: ["neutral", "Unknown"],
  pending: ["warning", "Pending"], provisioning: ["info", "Provisioning"], suspended: ["danger", "Suspended"], failed: ["danger", "Failed"],
  terminated: ["neutral", "Terminated"], cancelled: ["neutral", "Cancelled"],
  paid: ["success", "Paid"], unpaid: ["warning", "Unpaid"], partially_paid: ["warning", "Partly paid"], overdue: ["danger", "Overdue"], void: ["neutral", "Void"], refunded: ["neutral", "Refunded"],
  succeeded: ["success", "Succeeded"], initiated: ["neutral", "Started"], partially_refunded: ["neutral", "Partly refunded"], disputed: ["danger", "Disputed"],
  expiring: ["warning", "Expiring soon"], expired: ["danger", "Expired"], redemption: ["danger", "Redemption"], pending_registration: ["info", "Registering"],
  pending_transfer_in: ["info", "Transfer in"], transferred_out: ["neutral", "Transferred out"], pending_delete: ["danger", "Pending delete"],
  trialing: ["info", "Trial"], past_due: ["danger", "Past due"],
  open: ["info", "Open"], awaiting_staff: ["info", "Waiting for support"], awaiting_customer: ["warning", "Waiting for you"], on_hold: ["neutral", "On hold"], resolved: ["success", "Resolved"], closed: ["neutral", "Closed"],
  ok: ["success", "OK"], missing: ["warning", "Missing"], invalid: ["danger", "Invalid"], disabled: ["neutral", "Disabled"],
  done: ["success", "Done"], verified: ["success", "Verified"], needs_review: ["warning", "Needs review"], needs_verification: ["warning", "Needs verification"], waiting: ["info", "Waiting"],
  deleting: ["warning", "Deleting"], external: ["neutral", "Elsewhere"], todo: ["warning", "To do"], blocked: ["neutral", "Waiting"], optional: ["neutral", "Optional"],
  queued: ["info", "Queued"], retrying: ["warning", "Retrying"], dead: ["danger", "Failed"],
  low: ["neutral", "Low"], normal: ["neutral", "Normal"], high: ["warning", "High"], urgent: ["danger", "Urgent"],
};

export function statusOf(s: string): { tone: Tone; label: string } {
  const [tone, label] = STATUS[s] ?? ["neutral", s.replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase())];
  return { tone, label };
}
