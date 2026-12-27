"use server";
import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import QRCode from "qrcode";
import { backend } from "@/lib/auth/backend";
import { clearSessionCookie } from "@/lib/auth/cookies";
import { fromProblem, str, type FormState } from "@/lib/auth/form";

/* Signed-in customer actions. Each calls Laravel with the session cookie; Laravel enforces every rule. */

const auth = "customer" as const;

async function call<T = unknown>(path: string, method: "POST" | "PATCH" | "DELETE", body?: unknown) {
  const r = await backend<T>(path, { method, body, auth });
  if (!r.ok && r.status === 401) {
    await clearSessionCookie("customer");
    redirect("/login?expired=1");
  }
  return r;
}

export async function updateProfileAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await call("/auth/me", "PATCH", { name: str(form, "name"), phone: str(form, "phone") || null, timezone: str(form, "timezone") || null });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account", "layout");
  return { status: "ok", message: "Profile saved." };
}

export async function resendVerificationAction(): Promise<FormState> {
  const r = await call("/auth/email/resend", "POST");
  return r.ok ? { status: "ok", message: "Verification email sent. Check your inbox." } : fromProblem(r.problem);
}

export async function changePasswordAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await call<{ sessions_revoked: number }>("/auth/password/change", "POST", {
    current_password: String(form.get("current_password") ?? "") || undefined,
    password: String(form.get("password") ?? ""), password_confirmation: String(form.get("password_confirmation") ?? ""),
  });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/security");
  return { status: "ok", message: `Password saved.${r.data.sessions_revoked ? ` ${r.data.sessions_revoked} other session${r.data.sessions_revoked > 1 ? "s were" : " was"} signed out.` : ""}` };
}

export async function startMfaSetupAction(): Promise<FormState> {
  const r = await call<{ secret: string; otpauth_url: string }>("/auth/mfa/setup", "POST");
  if (!r.ok) return fromProblem(r.problem);
  const qr = await QRCode.toString(r.data.otpauth_url, { type: "svg", margin: 1, errorCorrectionLevel: "M" });
  return { status: "ok", data: { secret: r.data.secret, qr } };
}

export async function confirmMfaAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await call<{ recovery_codes: string[] }>("/auth/mfa/confirm", "POST", { code: str(form, "code").replace(/\s/g, "") });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/security");
  return { status: "ok", message: "Two-factor authentication is on.", data: { recovery_codes: r.data.recovery_codes } };
}

export async function disableMfaAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await call("/auth/mfa/disable", "POST", { password: String(form.get("password") ?? ""), code: str(form, "code").replace(/\s/g, "") });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/security");
  return { status: "ok", message: "Two-factor authentication is off." };
}

export async function regenerateRecoveryCodesAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await call<{ recovery_codes: string[] }>("/auth/mfa/recovery-codes", "POST", { code: str(form, "code").replace(/\s/g, "") });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/security");
  return { status: "ok", message: "New recovery codes generated. Your old codes no longer work.", data: { recovery_codes: r.data.recovery_codes } };
}

export async function revokeSessionAction(form: FormData): Promise<void> {
  await call(`/auth/sessions/${Number(form.get("id"))}`, "DELETE");
  revalidatePath("/account/sessions");
}

export async function revokeOtherSessionsAction(): Promise<void> {
  await call("/auth/sessions", "DELETE");
  revalidatePath("/account/sessions");
}

export async function renameDeviceAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await call(`/auth/devices/${str(form, "id")}`, "PATCH", { label: str(form, "label") });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/sessions");
  return { status: "ok", message: "Device renamed." };
}

export async function revokeDeviceAction(form: FormData): Promise<void> {
  await call(`/auth/devices/${str(form, "id")}`, "DELETE");
  revalidatePath("/account/sessions");
}

export async function untrustDeviceAction(form: FormData): Promise<void> {
  await call(`/auth/devices/${str(form, "id")}/trust`, "DELETE");
  revalidatePath("/account/sessions");
}

export async function unlinkSocialAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await call(`/auth/social-accounts/${str(form, "id")}`, "DELETE");
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/security");
  return { status: "ok", message: "Sign-in method removed." };
}

export async function markNotificationsReadAction(): Promise<void> {
  await call("/auth/notifications/read", "POST");
  revalidatePath("/account", "layout");
}

/* ── Organisations ─────────────────────────────────────────────────────── */

export async function createOrganizationAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await call<{ id: string }>("/organizations", "POST", { name: str(form, "name"), default_currency: str(form, "default_currency") || undefined });
  if (!r.ok) return fromProblem(r.problem);
  redirect(`/account/organizations/${r.data.id}`);
}

export async function updateOrganizationAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "org");
  const r = await call(`/organizations/${id}`, "PATCH", { name: str(form, "name"), legal_name: str(form, "legal_name") || null, tax_id: str(form, "tax_id") || null });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/organizations/${id}`);
  return { status: "ok", message: "Organisation details saved." };
}

export async function inviteMemberAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "org");
  const r = await call(`/organizations/${id}/invitations`, "POST", { email: str(form, "email"), role: str(form, "role") });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/organizations/${id}`);
  return { status: "ok", message: `Invitation sent to ${str(form, "email")}.` };
}

export async function invitationAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "org");
  const inv = str(form, "invitation");
  const resend = form.get("op") === "resend";
  const r = await call(`/organizations/${id}/invitations/${inv}${resend ? "/resend" : ""}`, resend ? "POST" : "DELETE");
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/organizations/${id}`);
  return { status: "ok", message: resend ? "Invitation sent again with a new link." : "Invitation withdrawn." };
}

export async function memberAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "org");
  const member = str(form, "member");
  const remove = form.get("op") === "remove";
  const r = await call(`/organizations/${id}/members/${member}`, remove ? "DELETE" : "PATCH", remove ? undefined : { role: str(form, "role") });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/organizations/${id}`);
  return { status: "ok", message: remove ? "Member removed." : "Role updated." };
}

export async function leaveOrganizationAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await call(`/organizations/${str(form, "org")}/leave`, "POST");
  if (!r.ok) return fromProblem(r.problem);
  redirect("/account/organizations?left=1");
}

export async function transferOwnershipAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "org");
  const r = await call(`/organizations/${id}/transfer-ownership`, "POST", {
    member_id: str(form, "member_id"), password: String(form.get("password") ?? "") || undefined, code: str(form, "code") || undefined,
  });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/organizations/${id}`);
  return { status: "ok", message: "Ownership transferred. You are now an administrator of this organisation." };
}

export async function createApiTokenAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "org");
  const r = await call<{ token: string; name: string }>(`/organizations/${id}/api-tokens`, "POST", {
    name: str(form, "name"), scopes: form.getAll("scopes").map(String), expires_in_days: Number(form.get("expires_in_days") ?? 90),
    environment: str(form, "environment") === "sandbox" ? "sandbox" : "live",
    rate_limit_per_minute: str(form, "rate_limit_per_minute") ? Number(str(form, "rate_limit_per_minute")) : undefined,
    ip_allowlist: str(form, "ip_allowlist").split(/[\s,]+/).filter(Boolean),
  });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/organizations/${id}`);
  revalidatePath("/account/api");
  return { status: "ok", message: "Token created. Copy it now: it won’t be shown again.", data: { token: r.data.token } };
}

export async function revokeApiTokenAction(form: FormData): Promise<void> {
  const id = str(form, "org");
  await call(`/organizations/${id}/api-tokens/${Number(form.get("token"))}`, "DELETE");
  revalidatePath(`/account/organizations/${id}`);
}
