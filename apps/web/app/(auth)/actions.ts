"use server";
import { redirect } from "next/navigation";
import { revalidatePath } from "next/cache";
import { backend } from "@/lib/auth/backend";
import { clearChallenge, clearSessionCookie, ensureDeviceId, readChallenge, setChallenge, setSessionCookie } from "@/lib/auth/cookies";
import { fromProblem, str, type FormState } from "@/lib/auth/form";
import { safeNext } from "@/lib/auth/session";
import { claimGuestCart } from "@/lib/cart/server";
import type { AuthTokens, LoginResult } from "@/lib/auth/types";

/* Customer authentication Server Actions. Tokens go straight from Laravel into httpOnly cookies. */

async function startSession(auth: AuthTokens, remember: boolean, next: string): Promise<never> {
  await setSessionCookie("customer", auth.token, auth.expires_at, remember);
  await clearChallenge("customer");
  await claimGuestCart(auth.token);
  redirect(next);
}

export async function loginAction(_: FormState, form: FormData): Promise<FormState> {
  const deviceId = await ensureDeviceId();
  const remember = form.get("remember") === "1";
  const next = safeNext(form.get("next"), "/account");
  const r = await backend<LoginResult>("/auth/login", { body: { email: str(form, "email"), password: String(form.get("password") ?? ""), remember }, deviceId });
  if (!r.ok) return fromProblem(r.problem);
  if (r.data.mfa_required) {
    await setChallenge("customer", r.data.challenge_token, remember);
    redirect(`/login/verify?next=${encodeURIComponent(next)}`);
  }
  return startSession(r.data.auth, remember, next);
}

export async function mfaAction(_: FormState, form: FormData): Promise<FormState> {
  const c = await readChallenge("customer");
  if (!c) return { status: "error", message: "Your sign-in timed out. Please sign in again." };
  const deviceId = await ensureDeviceId();
  const useRecovery = form.get("mode") === "recovery";
  const r = await backend<{ auth: AuthTokens }>("/auth/login/mfa", {
    deviceId,
    body: {
      challenge_token: c.challenge,
      ...(useRecovery ? { recovery_code: str(form, "recovery_code") } : { code: str(form, "code").replace(/\s/g, "") }),
      trust_device: form.get("trust_device") === "1",
    },
  });
  if (!r.ok) {
    if (["auth.challenge_invalid", "auth.challenge_used", "auth.challenge_exhausted", "auth.locked_out"].includes(r.problem.code)) await clearChallenge("customer");
    return fromProblem(r.problem);
  }
  return startSession(r.data.auth, c.remember, safeNext(form.get("next"), "/account"));
}

export async function registerAction(_: FormState, form: FormData): Promise<FormState> {
  const deviceId = await ensureDeviceId();
  const body = {
    name: str(form, "name"), email: str(form, "email"), password: String(form.get("password") ?? ""),
    company: str(form, "company") || undefined, accept_terms: form.get("accept_terms") === "1",
    marketing_consent: form.get("marketing_consent") === "1",
  };
  const r = await backend<{ auth: AuthTokens }>("/auth/register", { body, deviceId });
  if (!r.ok) return fromProblem(r.problem);
  return startSession(r.data.auth, false, safeNext(form.get("next"), "/account?welcome=1"));
}

export async function forgotPasswordAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await backend("/auth/password/forgot", { body: { email: str(form, "email") } });
  if (!r.ok && r.status !== 202) return fromProblem(r.problem);
  return { status: "ok", message: "If an account exists for that email, we’ve sent a link to reset the password. It expires in 60 minutes." };
}

export async function resetPasswordAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await backend("/auth/password/reset", {
    body: { token: str(form, "token"), email: str(form, "email"), password: String(form.get("password") ?? ""), password_confirmation: String(form.get("password_confirmation") ?? "") },
  });
  if (!r.ok) return fromProblem(r.problem);
  redirect("/login?reset=1");
}

export async function verifyEmailAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await backend("/auth/email/verify", {
    body: { id: str(form, "id"), hash: str(form, "hash"), expires: Number(form.get("expires")), signature: str(form, "signature") },
  });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account");
  return { status: "ok", message: "Your email address is verified." };
}

export async function logoutAction(): Promise<void> {
  await backend("/auth/logout", { method: "POST", auth: "customer" });
  await clearSessionCookie("customer");
  redirect("/login?signed_out=1");
}

export async function acceptInvitationAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await backend<{ organization_id: string }>("/invitations/accept", { body: { token: str(form, "token") }, auth: "customer" });
  if (!r.ok) {
    if (r.status === 401) redirect(`/login?next=${encodeURIComponent(`/invite?token=${str(form, "token")}`)}`);
    return fromProblem(r.problem);
  }
  redirect(`/account/organizations/${r.data.organization_id}?joined=1`);
}
