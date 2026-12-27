"use server";
import { revalidatePath } from "next/cache";
import { backend } from "@/lib/auth/backend";
import { fromProblem, type FormState } from "@/lib/auth/form";
import { getActiveOrg } from "@/lib/portal/org";
import type { PlanOptions } from "@/lib/compute/types";

/* Customer server changes. The organisation comes from the session; ids and sub-paths are matched against strict
   patterns, so only the documented endpoints can be reached. Each change carries an Idempotency-Key minted once by
   the form, so a double click sends one change. */

const ID = /^[0-9a-z]{26}$/;
const SUB = /^(actions\/(start|stop|force_stop|reboot|hard_reboot|rescue_on|rescue_off|auto_backup_on|auto_backup_off)|reinstall|(snapshots|backups)|(snapshots|backups)\/[0-9a-z:]{3,40}\/(delete|restore)|firewall|rdns)$/;

export async function serverMutate(server: string, sub: string, method: "POST" | "PUT", body: Record<string, unknown>, key: string): Promise<FormState> {
  const active = await getActiveOrg();
  if (!active) return { status: "error", message: "Sign in again." };
  if (!ID.test(server) || !SUB.test(sub)) return { status: "error", message: "Invalid request." };
  const res = await backend<Record<string, unknown>>(`/organizations/${active.org.id}/servers/${server}/${sub}`, {
    auth: "customer", method, body, headers: { "Idempotency-Key": key.replace(/[^A-Za-z0-9_-]/g, "").slice(0, 100) || crypto.randomUUID().replace(/-/g, "") },
  });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath(`/account/servers/${server}`);

  return { status: "ok", message: "Sent to the provider. This page updates when it is done.", data: (res.data ?? {}) as Record<string, unknown> };
}

/** One-time secrets: the root password, a console session, the monitoring agent token. Never cached, never logged. */
export async function serverSecret(server: string, kind: "root-password" | "console" | "agent"): Promise<FormState> {
  const active = await getActiveOrg();
  if (!active) return { status: "error", message: "Sign in again." };
  if (!ID.test(server) || !["root-password", "console", "agent"].includes(kind)) return { status: "error", message: "Invalid request." };
  const res = await backend<Record<string, unknown>>(`/organizations/${active.org.id}/servers/${server}/${kind}`, { auth: "customer", method: "POST", headers: { "Idempotency-Key": crypto.randomUUID().replace(/-/g, "") } });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath(`/account/servers/${server}`);

  return { status: "ok", message: "", data: (res.data ?? {}) as Record<string, unknown> };
}

export async function revokeAgent(server: string): Promise<FormState> {
  const active = await getActiveOrg();
  if (!active || !ID.test(server)) return { status: "error", message: "Invalid request." };
  const res = await backend<unknown>(`/organizations/${active.org.id}/servers/${server}/agent`, { auth: "customer", method: "DELETE", headers: { "Idempotency-Key": crypto.randomUUID().replace(/-/g, "") } });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath(`/account/servers/${server}`);

  return { status: "ok", message: "The agent token no longer works." };
}

export async function addSshKey(name: string, publicKey: string): Promise<FormState> {
  const active = await getActiveOrg();
  if (!active) return { status: "error", message: "Sign in again." };
  const res = await backend<Record<string, unknown>>(`/organizations/${active.org.id}/ssh-keys`, { auth: "customer", method: "POST", body: { name: name.trim(), public_key: publicKey.trim() } });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath("/account/ssh-keys");

  return { status: "ok", message: "Key saved.", data: (res.data ?? {}) as Record<string, unknown> };
}

export async function deleteSshKey(id: string): Promise<FormState> {
  const active = await getActiveOrg();
  if (!active || !ID.test(id)) return { status: "error", message: "Invalid request." };
  const res = await backend<unknown>(`/organizations/${active.org.id}/ssh-keys/${id}`, { auth: "customer", method: "DELETE" });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath("/account/ssh-keys");

  return { status: "ok", message: "Key removed. Servers that already have it keep it until you reinstall them." };
}

/** What the order wizard may offer for a plan: the public choices, plus the organisation's keys when signed in. Null for plans that are not server plans. */
export type OptionsResult = { options: PlanOptions; signedIn: boolean } | { error: string } | null;

/** null = not a server plan (the wizard shows nothing); { error } = it is, but the options could not be loaded. */
export async function loadServerOptions(planId: string): Promise<OptionsResult> {
  if (!ID.test(planId)) return null;
  const active = await getActiveOrg();
  if (active) {
    const r = await backend<PlanOptions>(`/organizations/${active.org.id}/compute/options?plan_id=${planId}`, { auth: "customer" });
    if (r.ok) return { options: r.data, signedIn: true };
  }
  const r = await backend<PlanOptions>(`/compute/plans/${planId}/options`);
  if (r.ok) return { options: r.data, signedIn: Boolean(active) };
  return r.status === 404 || r.status === 422 ? null : { error: r.problem.detail || "The server options could not be loaded." };
}
