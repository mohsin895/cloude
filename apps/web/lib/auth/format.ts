/* Dates from the API are ISO 8601 with the display-timezone offset already applied; show them as written. */
export function formatDateTime(iso: string | null | undefined): string {
  if (!iso) return "—";
  const m = iso.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);
  if (!m) return iso;
  const months = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
  return `${Number(m[3])} ${months[Number(m[2]) - 1]} ${m[1]}, ${m[4]}:${m[5]}`;
}

export function formatDate(iso: string | null | undefined): string {
  return formatDateTime(iso).replace(/, \d{2}:\d{2}$/, "");
}

export const AUTH_METHOD: Record<string, string> = {
  password: "Password", "password+totp": "Password + authenticator", "password+recovery_code": "Password + recovery code",
  "password+trusted_device": "Password (trusted browser)", api_token: "API token",
};

export function authMethodLabel(m: string | null): string {
  if (!m) return "—";
  if (AUTH_METHOD[m]) return AUTH_METHOD[m];
  const [base, second] = m.split("+");
  const provider = base.startsWith("social:") ? base.slice(7).replace(/^./, (c) => c.toUpperCase()) : base;
  return second ? `${provider} + ${second === "totp" ? "authenticator" : second.replace("_", " ")}` : provider;
}

export const ROLE_LABEL = { owner: "Owner", admin: "Administrator", billing: "Billing", technical: "Technical" } as const;
