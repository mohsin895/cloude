"use server";
import { revalidatePath } from "next/cache";
import { headers } from "next/headers";
import { redirect } from "next/navigation";
import { backend } from "@/lib/auth/backend";
import { paymentRedirect } from "@/lib/auth/session";
import { fromProblem, str, type FormState } from "@/lib/auth/form";
import type { PayNext } from "@/lib/api/orders";
import { getActiveOrg } from "@/lib/portal/org";

/* Billing Server Actions. The organisation always comes from the server-side session, never from the
   form. Money-moving calls carry an Idempotency-Key minted once per rendered form, so a double click
   or a retried request cannot pay or add funds twice. Whether a payment succeeded is decided by the
   API (which asks the provider), never here. */

async function orgId(): Promise<string> {
  const a = await getActiveOrg();
  if (!a) redirect("/account/organizations");
  return a.org.id;
}

async function origin(): Promise<string> {
  const h = await headers();
  const host = h.get("x-forwarded-host") ?? h.get("host") ?? "localhost:3000";
  const proto = h.get("x-forwarded-proto") ?? (host.startsWith("localhost") || host.startsWith("127.") ? "http" : "https");
  return `${proto}://${host}`;
}

function idem(form: FormData, suffix = ""): string {
  const k = str(form, "idempotency_key").replace(/[^A-Za-z0-9_-]/g, "");
  return (k.length >= 16 ? k : crypto.randomUUID().replace(/-/g, "")) + suffix;
}

const ULID = /^[0-9a-z]{26}$/;

function follow(next: PayNext, done: string): never {
  if (next.type === "redirect") redirect(paymentRedirect(next.url, done));
  redirect(done);
}

export async function payInvoiceAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const invoice = str(form, "invoice");
  if (!ULID.test(invoice)) return { status: "error", message: "Invalid invoice." };
  const r = await backend<{ payment: { id: string }; next: PayNext }>(`/organizations/${org}/billing/invoices/${invoice}/pay`, {
    auth: "customer", method: "POST", headers: { "Idempotency-Key": idem(form, "-pay") },
    body: { method: str(form, "method"), return_url: `${await origin()}/account/billing/invoices/${invoice}/return` },
  });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/billing/invoices/${invoice}`);
  follow(r.data.next, `/account/billing/invoices/${invoice}${r.data.next.type === "completed" ? "?paid=1" : ""}`);
}

export async function reportInvoiceTransferAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const invoice = str(form, "invoice");
  const payment = str(form, "payment");
  if (!ULID.test(invoice) || !ULID.test(payment)) return { status: "error", message: "Invalid request." };
  const r = await backend(`/organizations/${org}/billing/invoices/${invoice}/payments/${payment}/bank-transfer`, { auth: "customer", method: "POST", body: { reference: str(form, "reference") } });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/billing/invoices/${invoice}`);
  return { status: "ok", message: "Thanks. We’ll check the transfer against our bank statement and email you once it’s confirmed." };
}

export async function resendInvoiceAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const invoice = str(form, "invoice");
  if (!ULID.test(invoice)) return { status: "error", message: "Invalid invoice." };
  const r = await backend<{ recipients: string[] }>(`/organizations/${org}/billing/invoices/${invoice}/resend`, { auth: "customer", method: "POST" });
  if (!r.ok) return fromProblem(r.problem);
  return { status: "ok", message: r.data.recipients.length ? `Sent to ${r.data.recipients.join(", ")}.` : "There is no billing contact to send it to." };
}

export async function addFundsAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const raw = str(form, "amount").trim();
  if (!/^\d+(\.\d{1,2})?$/.test(raw)) return { status: "error", fieldErrors: { amount: "Enter an amount, e.g. 2500 or 2500.50." } };
  const [a, b = ""] = raw.split(".");
  const minor = Number(a) * 100 + Number((b + "00").slice(0, 2));
  const r = await backend<{ invoice: { id: string }; payment: { id: string }; next: PayNext }>(`/organizations/${org}/billing/wallet/deposits`, {
    auth: "customer", method: "POST", headers: { "Idempotency-Key": idem(form, "-deposit") },
    body: { currency: str(form, "currency"), amount_minor: minor, method: str(form, "method"), return_url: `${await origin()}/account/billing/invoices/__INVOICE__/return` },
  });
  if (!r.ok) {
    const s = fromProblem(r.problem);
    return { ...s, fieldErrors: { ...s.fieldErrors, ...(s.fieldErrors?.amount_minor ? { amount: s.fieldErrors.amount_minor } : {}) } };
  }
  const { invoice, payment, next } = r.data;
  if (next.type === "redirect") redirect(paymentRedirect(next.url, `/account/billing/invoices/${invoice.id}`));
  redirect(`/account/billing/invoices/${invoice.id}?deposit=1&payment=${payment.id}`);
}

export async function changePlanAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const sub = str(form, "subscription");
  if (!ULID.test(sub)) return { status: "error", message: "Invalid subscription." };
  const r = await backend<{ applied: boolean; invoice: { id: string; number: string; total_minor: number } | null }>(`/organizations/${org}/billing/subscriptions/${sub}/change`, {
    auth: "customer", method: "POST", headers: { "Idempotency-Key": idem(form, "-change") },
    body: { plan_id: str(form, "plan_id"), when: str(form, "when"), expected_charge_minor: Number(form.get("expected_charge_minor") ?? -1) },
  });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/billing/subscriptions/${sub}`);
  if (r.data.invoice) redirect(`/account/billing/invoices/${r.data.invoice.id}?upgrade=1`);
  redirect(`/account/billing/subscriptions/${sub}?changed=${r.data.applied ? "now" : "scheduled"}`);
}

export async function cancelScheduleAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const sub = str(form, "subscription");
  const schedule = str(form, "schedule");
  if (!ULID.test(sub) || !ULID.test(schedule)) return { status: "error", message: "Invalid request." };
  const r = await backend(`/organizations/${org}/billing/subscriptions/${sub}/schedules/${schedule}`, { auth: "customer", method: "DELETE" });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/billing/subscriptions/${sub}`);
  return { status: "ok", message: "The pending change was withdrawn." };
}

export async function billingSettingsAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const r = await backend(`/organizations/${org}/billing/settings`, {
    auth: "customer", method: "PATCH", body: { auto_pay_from_wallet: form.get("auto_pay_from_wallet") === "1", billing_email: str(form, "billing_email") || null },
  });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/billing/settings");
  return { status: "ok", message: "Billing settings saved." };
}

/* ---- Staff finance console ------------------------------------------------------------------- */

const STAFF_PATH = /^[a-z0-9_-]+(\/[a-z0-9_-]+)*$/;

/** One mutation in /staff/billing. Paths are checked against a strict pattern; the session is the staff cookie. */
export async function staffBilling(path: string, method: "POST" | "PUT" | "PATCH" | "DELETE", body?: unknown, idempotencyKey?: string): Promise<FormState> {
  if (!STAFF_PATH.test(path)) return { status: "error", message: "Invalid request." };
  const res = await backend<Record<string, unknown>>(`/staff/billing/${path}`, {
    auth: "staff", method, body, headers: idempotencyKey ? { "Idempotency-Key": idempotencyKey.replace(/[^A-Za-z0-9_-]/g, "").slice(0, 100) } : undefined,
  });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath("/admin/billing", "layout");
  return { status: "ok", message: method === "DELETE" ? "Deleted." : "Saved.", data: (res.data ?? {}) as Record<string, unknown> };
}
