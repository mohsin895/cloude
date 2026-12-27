"use server";
import { backend } from "@/lib/auth/backend";
import { fromProblem, str, type FormState } from "@/lib/auth/form";

export async function subscribeStatusAction(_: FormState, form: FormData): Promise<FormState> {
  const r = await backend("/public/status/subscribers", { auth: null, method: "POST", body: { email: str(form, "email") } });
  if (!r.ok) return fromProblem(r.problem);
  // The API answers the same for new and existing addresses, so this message must not claim more than it knows.
  return { status: "ok", message: "If that address can receive updates, a confirmation link is on its way. Nothing is sent until you open it." };
}

export async function confirmStatusAction(token: string): Promise<{ ok: boolean; message: string }> {
  if (!/^[A-Za-z0-9]{20,80}$/.test(token)) return { ok: false, message: "This link is not valid." };
  const r = await backend(`/public/status/subscribers/confirm/${token}`, { auth: null, method: "POST", body: {} });
  return r.ok ? { ok: true, message: "You are subscribed. We will email you when an incident or maintenance window is published, and when it ends." } : { ok: false, message: r.problem.detail };
}

export async function unsubscribeStatusAction(token: string): Promise<{ ok: boolean; message: string }> {
  if (!/^[0-9a-z]{26}\.[0-9a-f]{64}$/.test(token)) return { ok: false, message: "This link is not valid." };
  const r = await backend(`/public/status/subscribers/unsubscribe/${token}`, { auth: null, method: "POST", body: {} });
  return r.ok ? { ok: true, message: "You are unsubscribed. No more status emails will be sent to this address." } : { ok: false, message: r.problem.detail };
}
