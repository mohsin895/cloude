"use server";
import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { backend } from "@/lib/auth/backend";
import { fromProblem, str, type FormState } from "@/lib/auth/form";
import { getActiveOrg } from "@/lib/portal/org";

/* Customer domain changes. Every change is a request to the registrar that Laravel queues; the answer is "accepted", and the
   domain page shows the new value only once the registrar has confirmed it. The organisation always comes from the server-side
   session and the sub-path from a short allow-list, so a form cannot reach anything else. */

const ID = /^[0-9a-z]{26}$/;
const SUB = /^(nameservers|lock|privacy|dnssec|auto-renew|contacts)$/;
type Method = "PUT" | "POST" | "DELETE";

async function send(domain: string, sub: string, method: Method, body?: Record<string, unknown>): Promise<FormState> {
  const active = await getActiveOrg();
  if (!active) redirect("/account/organizations");
  if (!ID.test(domain)) return { status: "error", message: "Invalid request." };
  const path = sub === "transfer-out" || sub === "transfer" ? sub : SUB.test(sub) ? sub : null;
  if (!path) return { status: "error", message: "Invalid request." };
  const res = await backend<Record<string, unknown>>(`/organizations/${active.org.id}/domains/${domain}/${path}`, {
    auth: "customer", method, body, headers: { "Idempotency-Key": crypto.randomUUID().replace(/-/g, "") },
  });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath(`/account/domains/${domain}`);
  const message = (res.meta as Record<string, unknown> | undefined)?.message;
  return { status: "ok", message: typeof message === "string" ? message : "Sent to the registrar. This page shows the change once the registrar confirms it.", data: (res.data ?? {}) as Record<string, unknown> };
}

export async function nameserversAction(_: FormState, form: FormData): Promise<FormState> {
  const list = str(form, "nameservers").split(/[\s,]+/).map((s) => s.trim().toLowerCase()).filter(Boolean);
  return send(str(form, "domain"), "nameservers", "PUT", { nameservers: list });
}

export async function toggleAction(_: FormState, form: FormData): Promise<FormState> {
  const kind = str(form, "kind");
  const on = str(form, "on") === "1";
  const body = kind === "lock" ? { locked: on } : kind === "privacy" ? { privacy: on } : kind === "dnssec" ? { enabled: on } : null;
  if (!body) return { status: "error", message: "Invalid request." };
  return send(str(form, "domain"), kind, "PUT", body);
}

export async function transferOutAction(_: FormState, form: FormData): Promise<FormState> {
  return send(str(form, "domain"), "transfer-out", "POST", {});
}

export async function cancelTransferAction(_: FormState, form: FormData): Promise<FormState> {
  return send(str(form, "domain"), "transfer", "DELETE");
}

export async function contactAction(_: FormState, form: FormData): Promise<FormState> {
  const f = (k: string) => str(form, k);
  return send(f("domain"), "contacts", "PUT", {
    role: "registrant", first_name: f("first_name"), last_name: f("last_name"), organization: f("organization") || null, email: f("email"), phone: f("phone"),
    line1: f("line1"), city: f("city"), region: f("region") || null, postal_code: f("postal_code"), country_code: f("country_code").toUpperCase(),
  });
}

/** Bulk change for the selected domains. Each result is reported separately, so one refusal never hides the others. */
export async function bulkAction(_: FormState, form: FormData): Promise<FormState> {
  const active = await getActiveOrg();
  if (!active) redirect("/account/organizations");
  const ids = form.getAll("domain_ids").map(String).filter((i) => ID.test(i));
  const action = str(form, "action");
  if (ids.length === 0) return { status: "error", message: "Select at least one domain." };
  if (!["lock", "unlock", "privacy_on", "privacy_off", "auto_renew_on", "auto_renew_off", "nameservers"].includes(action)) return { status: "error", message: "Choose an action." };
  const ns = str(form, "nameservers").split(/[\s,]+/).map((s) => s.trim().toLowerCase()).filter(Boolean);
  const res = await backend<{ batch_id: string; queued: number; results: { fqdn: string | null; status: string; message?: string }[] }>(`/organizations/${active.org.id}/domains/bulk`, {
    auth: "customer", method: "POST", body: { action, domain_ids: ids, ...(action === "nameservers" ? { nameservers: ns } : {}) }, headers: { "Idempotency-Key": crypto.randomUUID().replace(/-/g, "") },
  });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath("/account/domains");
  const skipped = res.data.results.filter((r) => r.status === "skipped");
  const done = res.data.results.filter((r) => r.status === "done").length;
  const parts = [`${res.data.queued} sent to the registrar`, done ? `${done} updated` : "", skipped.length ? `${skipped.length} skipped: ${skipped.slice(0, 3).map((s) => `${s.fqdn ?? "unknown"} (${s.message})`).join("; ")}${skipped.length > 3 ? "…" : ""}` : ""].filter(Boolean);
  return { status: "ok", message: `${parts.join(". ")}.`, data: { batch_id: res.data.batch_id } };
}
