"use server";
import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { backend } from "@/lib/auth/backend";
import { fromProblem, str, type FormState } from "@/lib/auth/form";
import { getActiveOrg } from "@/lib/portal/org";

/* Customer email changes. The organisation always comes from the server-side session and every id is checked against the ULID pattern,
   so a form can only reach the endpoints built here. Every change is queued at the mail platform; the pages show the result once the
   platform has confirmed it. Mailbox passwords go from the form straight to the API: they are never returned, stored or logged. */

const ID = /^[0-9a-z]{26}$/;
type Method = "PUT" | "POST" | "DELETE";

async function send(path: string, method: Method, body: Record<string, unknown> | undefined, refresh: string, ok?: string): Promise<FormState> {
  const active = await getActiveOrg();
  if (!active) redirect("/account/organizations");
  const res = await backend<Record<string, unknown>>(`/organizations/${active.org.id}/email/${path}`, {
    auth: "customer", method, body, headers: { "Idempotency-Key": crypto.randomUUID().replace(/-/g, "") },
  });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath(refresh, "layout");
  return { status: "ok", message: ok ?? "Sent to the mail platform. This page shows the change once the platform has confirmed it.", data: (res.data ?? {}) as Record<string, unknown> };
}

const bad = (): FormState => ({ status: "error", message: "Invalid request." });
const pw = (form: FormData, key: string) => String(form.get(key) ?? "");
const lines = (v: string) => v.split(/[\s,;]+/).map((s) => s.trim().toLowerCase()).filter(Boolean);

export async function addDomainAction(_: FormState, form: FormData): Promise<FormState> {
  const service = str(form, "service");
  if (!ID.test(service)) return bad();
  const r = await send(`services/${service}/domains`, "POST", { domain: str(form, "domain").toLowerCase() }, "/account/email", "Domain added. Follow the steps on its page to prove you own it.");
  const id = r.status === "ok" ? String((r.data as { id?: string })?.id ?? "") : "";
  if (id && ID.test(id)) redirect(`/account/email/${id}`);
  return r;
}

export async function checkDnsAction(_: FormState, form: FormData): Promise<FormState> {
  const d = str(form, "domain");
  if (!ID.test(d)) return bad();
  const r = await send(`domains/${d}/check`, "POST", {}, `/account/email/${d}`, "Checked what the internet sees for your domain just now.");
  if (r.status === "ok" && (r.data as { lookup_failed?: boolean })?.lookup_failed) return { ...r, message: "Some DNS lookups did not answer, so those records show “could not check”. Try again in a minute." };
  return r;
}

export async function publishDnsAction(_: FormState, form: FormData): Promise<FormState> {
  const d = str(form, "domain");
  if (!ID.test(d)) return bad();
  const r = await send(`domains/${d}/dns/publish`, "POST", { include_mx: str(form, "include_mx") === "1", replace: str(form, "replace") === "1" }, `/account/email/${d}`);
  if (r.status !== "ok") return r;
  const result = ((r.data as { result?: { key: string; action: string; detail: string }[] })?.result ?? []);
  const conflicts = result.filter((x) => x.action === "conflict");
  const made = result.filter((x) => ["created", "updated"].includes(x.action)).length;
  return { status: "ok", message: `${made} record${made === 1 ? "" : "s"} added or updated.${conflicts.length ? ` Left alone because you already have something there: ${conflicts.map((c) => c.key).join(", ")}. Tick “replace existing records” to change them.` : ""}`, data: r.data };
}

export async function restoreMxAction(_: FormState, form: FormData): Promise<FormState> {
  const d = str(form, "domain");
  return ID.test(d) ? send(`domains/${d}/dns/restore-mx`, "POST", {}, `/account/email/${d}`, "Your earlier MX records are back in place.") : bad();
}

export async function mxModeAction(_: FormState, form: FormData): Promise<FormState> {
  const d = str(form, "domain");
  const mode = str(form, "mode");
  return ID.test(d) && ["hosted", "external"].includes(mode) ? send(`domains/${d}/mx-mode`, "PUT", { mode }, `/account/email/${d}`, "Saved.") : bad();
}

export async function dmarcAction(_: FormState, form: FormData): Promise<FormState> {
  const d = str(form, "domain");
  return ID.test(d) ? send(`domains/${d}/dmarc`, "PUT", { policy: str(form, "policy"), report_address: str(form, "report_address") || null }, `/account/email/${d}`, "Saved. Publish or update the DMARC record to match.") : bad();
}

export async function spamAction(_: FormState, form: FormData): Promise<FormState> {
  const d = str(form, "domain");
  return ID.test(d) ? send(`domains/${d}/spam`, "PUT", { spam_level: str(form, "spam_level"), phishing_protection: form.getAll("phishing_protection").map(String).at(-1) === "1", allow_senders: lines(str(form, "allow_senders")), block_senders: lines(str(form, "block_senders")) }, `/account/email/${d}`) : bad();
}

export async function deleteDomainAction(_: FormState, form: FormData): Promise<FormState> {
  const d = str(form, "domain");
  if (!ID.test(d)) return bad();
  const r = await send(`domains/${d}`, "DELETE", undefined, "/account/email");
  if (r.status === "ok") redirect("/account/email");
  return r;
}

export async function createMailboxAction(_: FormState, form: FormData): Promise<FormState> {
  const d = str(form, "domain");
  if (!ID.test(d)) return bad();
  const quota = str(form, "quota_mb");
  const r = await send(`domains/${d}/mailboxes`, "POST", { local_part: str(form, "local_part").toLowerCase(), name: str(form, "name") || null, password: pw(form, "password"), quota_mb: quota ? Number(quota) : null, force_password_change: str(form, "force_password_change") === "1" },
    `/account/email/${d}`, "Creating the mailbox. It appears as active once the mail platform has confirmed it.");
  // The browser clears a form after an action, so on a refusal hand back what was typed (never the password) and the form refills itself.
  return r.status === "error" ? { ...r, data: { local_part: str(form, "local_part"), name: str(form, "name"), quota_mb: quota } } : r;
}

export async function passwordAction(_: FormState, form: FormData): Promise<FormState> {
  const m = str(form, "mailbox");
  if (!ID.test(m)) return bad();
  if (pw(form, "password") !== pw(form, "confirm")) return { status: "error", message: "The two passwords are not the same.", fieldErrors: { confirm: "The two passwords are not the same." } };
  return send(`mailboxes/${m}/password`, "PUT", { password: pw(form, "password"), force_password_change: str(form, "force_password_change") === "1" }, `/account/email/mailbox/${m}`, "New password sent to the mail platform. It is never stored here.");
}

export async function quotaAction(_: FormState, form: FormData): Promise<FormState> {
  const m = str(form, "mailbox");
  return ID.test(m) ? send(`mailboxes/${m}/quota`, "PUT", { quota_mb: Number(str(form, "quota_mb")) }, `/account/email/mailbox/${m}`) : bad();
}

export async function suspendAction(_: FormState, form: FormData): Promise<FormState> {
  const m = str(form, "mailbox");
  const on = str(form, "on") === "1";
  return ID.test(m) ? send(`mailboxes/${m}/${on ? "suspend" : "unsuspend"}`, "POST", {}, `/account/email/mailbox/${m}`) : bad();
}

export async function deleteMailboxAction(_: FormState, form: FormData): Promise<FormState> {
  const m = str(form, "mailbox");
  if (!ID.test(m)) return bad();
  const r = await send(`mailboxes/${m}/delete`, "POST", { confirm: str(form, "confirm") }, `/account/email/mailbox/${m}`, "Deleting the mailbox and its mail. This cannot be undone.");
  if (r.status === "ok") redirect(`/account/email/${str(form, "domain")}`);
  return r;
}

export async function migrationAction(_: FormState, form: FormData): Promise<FormState> {
  const m = str(form, "mailbox");
  if (!ID.test(m)) return bad();
  return send(`mailboxes/${m}/migrations`, "POST", {
    host: str(form, "host").toLowerCase(), port: Number(str(form, "port") || 993), user: str(form, "user"), password: pw(form, "password"), encryption: str(form, "port") === "143" ? "tls" : "ssl",
    interval_minutes: Number(str(form, "interval_minutes") || 20), delete_from_source: str(form, "delete_from_source") === "1",
  }, `/account/email/mailbox/${m}`, "Migration queued. The source password is used once to set it up and is not kept.");
}

export async function removeMigrationAction(_: FormState, form: FormData): Promise<FormState> {
  const m = str(form, "mailbox");
  const g = str(form, "migration");
  return ID.test(m) && ID.test(g) ? send(`mailboxes/${m}/migrations/${g}`, "DELETE", undefined, `/account/email/mailbox/${m}`, "Migration removed.") : bad();
}
