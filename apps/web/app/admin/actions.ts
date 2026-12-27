"use server";
import { cookies } from "next/headers";
import { redirect } from "next/navigation";
import { revalidatePath } from "next/cache";
import QRCode from "qrcode";
import { backend } from "@/lib/auth/backend";
import { clearChallenge, clearSessionCookie, ensureDeviceId, readChallenge, setChallenge, setSessionCookie } from "@/lib/auth/cookies";
import { fromProblem, str, type FormState } from "@/lib/auth/form";
import type { AuthTokens, LoginResult } from "@/lib/auth/types";

/* Admin console actions. Staff tokens live in a separate httpOnly cookie scoped to /admin. */

const ENROL = { name: "ncl_admin_enrol", path: "/admin" };
const secure = process.env.NODE_ENV === "production" || process.env.NELSIS_SECURE_COOKIES === "true";

async function staffCall<T = unknown>(path: string, method: "POST" | "PATCH" | "DELETE", body?: unknown) {
  const r = await backend<T>(path, { method, body, auth: "staff" });
  if (!r.ok && r.status === 401) {
    await clearSessionCookie("staff");
    redirect("/admin/login?expired=1");
  }
  return r;
}

export async function staffLoginAction(_: FormState, form: FormData): Promise<FormState> {
  const deviceId = await ensureDeviceId();
  const r = await backend<LoginResult>("/staff/auth/login", { body: { email: str(form, "email"), password: String(form.get("password") ?? "") }, deviceId });
  if (!r.ok) return fromProblem(r.problem);
  if (r.data.mfa_required) {
    await setChallenge("staff", r.data.challenge_token);
    redirect("/admin/login/verify");
  }
  if (r.data.mfa_enrollment_required) {
    (await cookies()).set(ENROL.name, r.data.auth.token, { httpOnly: true, secure, sameSite: "strict", path: ENROL.path, maxAge: 900 });
    redirect("/admin/enroll");
  }
  await setSessionCookie("staff", r.data.auth.token, r.data.auth.expires_at, false);
  redirect("/admin");
}

export async function staffMfaAction(_: FormState, form: FormData): Promise<FormState> {
  const c = await readChallenge("staff");
  if (!c) return { status: "error", message: "Your sign-in timed out. Please sign in again." };
  const useRecovery = form.get("mode") === "recovery";
  const r = await backend<{ auth: AuthTokens }>("/staff/auth/login/mfa", {
    deviceId: await ensureDeviceId(),
    body: { challenge_token: c.challenge, ...(useRecovery ? { recovery_code: str(form, "recovery_code") } : { code: str(form, "code").replace(/\s/g, "") }) },
  });
  if (!r.ok) {
    if (["auth.challenge_invalid", "auth.challenge_used", "auth.challenge_exhausted", "auth.locked_out"].includes(r.problem.code)) await clearChallenge("staff");
    return fromProblem(r.problem);
  }
  await clearChallenge("staff");
  await setSessionCookie("staff", r.data.auth.token, r.data.auth.expires_at, false);
  redirect("/admin");
}

async function enrolToken(): Promise<string | null> {
  return (await cookies()).get(ENROL.name)?.value ?? null;
}

export async function staffEnrolStartAction(): Promise<FormState> {
  const token = await enrolToken();
  if (!token) return { status: "error", message: "Your enrolment window closed. Sign in again." };
  const r = await backend<{ secret: string; otpauth_url: string }>("/staff/auth/mfa/setup", { method: "POST", auth: { token } });
  if (!r.ok) return fromProblem(r.problem);
  return { status: "ok", data: { secret: r.data.secret, qr: await QRCode.toString(r.data.otpauth_url, { type: "svg", margin: 1 }) } };
}

export async function staffEnrolConfirmAction(_: FormState, form: FormData): Promise<FormState> {
  const token = await enrolToken();
  if (!token) return { status: "error", message: "Your enrolment window closed. Sign in again." };
  const r = await backend<{ recovery_codes: string[] }>("/staff/auth/mfa/confirm", { body: { code: str(form, "code").replace(/\s/g, "") }, auth: { token } });
  if (!r.ok) return fromProblem(r.problem);
  (await cookies()).set(ENROL.name, "", { path: ENROL.path, maxAge: 0 });
  return { status: "ok", message: "Two-factor authentication is on. Save your recovery codes, then sign in again.", data: { recovery_codes: r.data.recovery_codes } };
}

export async function staffResetPasswordAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await backend("/staff/auth/password/reset", {
    body: { token: str(form, "token"), email: str(form, "email"), password: String(form.get("password") ?? ""), password_confirmation: String(form.get("password_confirmation") ?? "") },
  });
  if (!r.ok) return fromProblem(r.problem);
  redirect("/admin/login?reset=1");
}

export async function staffLogoutAction(): Promise<void> {
  await backend("/staff/auth/logout", { method: "POST", auth: "staff" });
  await clearSessionCookie("staff");
  redirect("/admin/login?signed_out=1");
}

export async function staffChangePasswordAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await staffCall<{ sessions_revoked: number }>("/staff/auth/password/change", "POST", {
    current_password: String(form.get("current_password") ?? ""), password: String(form.get("password") ?? ""), password_confirmation: String(form.get("password_confirmation") ?? ""),
  });
  return r.ok ? { status: "ok", message: "Password changed. Other sessions were signed out." } : fromProblem(r.problem);
}

export async function staffRevokeSessionAction(form: FormData): Promise<void> {
  const id = form.get("id");
  await staffCall(id ? `/staff/auth/sessions/${Number(id)}` : "/staff/auth/sessions", "DELETE");
  revalidatePath("/admin/security");
}

export async function createStaffAction(_: FormState, form: FormData): Promise<FormState> {
  const ips = str(form, "allowed_ips").split(/[\s,]+/).filter(Boolean);
  const r = await staffCall("/staff/users", "POST", { name: str(form, "name"), email: str(form, "email"), role_ids: form.getAll("role_ids").map(String), allowed_ips: ips.length ? ips : null });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/admin/staff");
  return { status: "ok", message: `Account created. ${str(form, "email")} will receive a link to set a password.` };
}

export async function updateStaffAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "id");
  const ips = str(form, "allowed_ips").split(/[\s,]+/).filter(Boolean);
  const r = await staffCall(`/staff/users/${id}`, "PATCH", { status: str(form, "status"), role_ids: form.getAll("role_ids").map(String), allowed_ips: ips.length ? ips : null });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/admin/staff");
  return { status: "ok", message: "Saved." };
}

export async function staffUserOpAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "id");
  const op = str(form, "op");
  const r = op === "reset-mfa" ? await staffCall(`/staff/users/${id}/reset-mfa`, "POST") : await staffCall<{ revoked: number }>(`/staff/users/${id}/sessions`, "DELETE");
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/admin/staff");
  return { status: "ok", message: op === "reset-mfa" ? "Two-factor authentication reset. They’ll enrol again at next sign-in." : "All of their sessions were signed out." };
}

export async function saveRoleAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "id");
  const permissions = form.getAll("permissions").map(String);
  const r = id
    ? await staffCall(`/staff/roles/${id}`, "PATCH", { name: str(form, "name"), permissions })
    : await staffCall("/staff/roles", "POST", { slug: str(form, "slug"), name: str(form, "name"), permissions });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/admin/roles");
  return { status: "ok", message: id ? "Role saved." : "Role created." };
}

export async function deleteRoleAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await staffCall(`/staff/roles/${str(form, "id")}`, "DELETE");
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/admin/roles");
  return { status: "ok", message: "Role deleted." };
}

export async function blockIpAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await staffCall("/staff/security/ip-blocks", "POST", { cidr: str(form, "cidr"), reason: str(form, "reason"), expires_at: str(form, "expires_at") || null });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/admin/security");
  return { status: "ok", message: "Blocked." };
}

export async function unblockIpAction(form: FormData): Promise<void> {
  await staffCall(`/staff/security/ip-blocks/${str(form, "id")}`, "DELETE");
  revalidatePath("/admin/security");
}
