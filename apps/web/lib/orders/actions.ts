"use server";
import { revalidatePath } from "next/cache";
import { headers } from "next/headers";
import { redirect } from "next/navigation";
import { backend } from "@/lib/auth/backend";
import { paymentRedirect } from "@/lib/auth/session";
import { fromProblem, str, type FormState } from "@/lib/auth/form";
import { getActiveOrg } from "@/lib/portal/org";
import type { OrderDetail, PayNext } from "@/lib/api/orders";
import { trackingFromCookies } from "@/lib/tracking-server";

/* Checkout and payment Server Actions. The organisation comes from the server-side active
   organisation; every money-moving call carries an Idempotency-Key, so a double click or a retried
   request can never create a second order or payment. Payment success is never decided here:
   Laravel asks the provider. */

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

function key(form: FormData, suffix = ""): string {
  const k = str(form, "idempotency_key").replace(/[^A-Za-z0-9_-]/g, "");
  return (k.length >= 16 ? k : crypto.randomUUID().replace(/-/g, "")) + suffix;
}

/** Start paying and follow the provider's next step. Never returns on success. */
async function startPayment(org: string, orderId: string, method: string, idem: string): Promise<{ problem: string } | never> {
  const r = await backend<{ payment: { id: string }; next: PayNext }>(`/organizations/${org}/orders/${orderId}/payments`, {
    auth: "customer", method: "POST", body: { method, return_url: `${await origin()}/account/orders/${orderId}/return` }, headers: { "Idempotency-Key": idem },
  });
  if (!r.ok) return { problem: r.problem.detail };
  if (r.data.next.type === "redirect") redirect(paymentRedirect(r.data.next.url, `/account/orders/${orderId}`));
  redirect(`/account/orders/${orderId}${r.data.next.type === "completed" ? "?paid=1" : ""}`);
}

export async function placeOrderAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const idem = key(form);
  const body = {
    contact: { name: str(form, "contact_name"), email: str(form, "contact_email"), phone: str(form, "contact_phone") || null },
    company: str(form, "company_name") ? { name: str(form, "company_name"), tax_id: str(form, "company_tax_id") || null } : null,
    billing_address: {
      line1: str(form, "line1"), line2: str(form, "line2") || null, city: str(form, "city"), region: str(form, "region") || null,
      postal_code: str(form, "postal_code") || null, country: str(form, "country"),
    },
    payment_method: str(form, "payment_method") || null,
    expected_total_minor: Number(form.get("expected_total_minor") ?? -1),
    accept_terms: form.get("accept_terms") === "1",
    save_address: form.get("save_address") === "1",
    // Consent flags and ad identifiers come from the visitor's own cookies, read here on the server; never from form fields.
    tracking: await trackingFromCookies(`${await origin()}/checkout`),
  };
  const r = await backend<OrderDetail>(`/organizations/${org}/checkout`, { auth: "customer", method: "POST", body, headers: { "Idempotency-Key": idem } });
  if (!r.ok) {
    const state = fromProblem(r.problem);
    const remap: Record<string, string> = {};
    for (const [k, v] of Object.entries(state.fieldErrors ?? {})) remap[k.replace(/^contact\./, "contact_").replace(/^company\./, "company_").replace(/^billing_address\./, "")] = v;
    return { ...state, fieldErrors: remap, data: { code: r.problem.code, totals: r.problem.totals } };
  }
  revalidatePath("/cart");
  const order = r.data;
  if (order.total_minor === 0 || !body.payment_method) redirect(`/account/orders/${order.id}?placed=1`);
  const paid = await startPayment(org, order.id, body.payment_method, `${idem}-pay`);
  // The order exists; payment could not start. Send the customer to the order to try again.
  redirect(`/account/orders/${order.id}?placed=1&payment_error=${encodeURIComponent(paid.problem)}`);
}

export async function payOrderAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const res = await startPayment(org, str(form, "order"), str(form, "method"), key(form, "-pay"));
  return { status: "error", message: res.problem };
}

export async function reportTransferAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const order = str(form, "order");
  const r = await backend(`/organizations/${org}/orders/${order}/payments/${str(form, "payment")}/bank-transfer`, { auth: "customer", method: "POST", body: { reference: str(form, "reference") } });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/orders/${order}`);
  return { status: "ok", message: "Thank you. We’ll confirm the transfer as soon as it reaches our account and email you." };
}

export async function cancelOrderAction(_: FormState, form: FormData): Promise<FormState> {
  const org = await orgId();
  const order = str(form, "order");
  const r = await backend(`/organizations/${org}/orders/${order}/cancel`, { auth: "customer", method: "POST", body: {} });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/orders/${order}`);
  return { status: "ok", message: "Order cancelled. You have not been charged." };
}

/** The sandbox page's buttons (development only; the API refuses in production). */
export async function sandboxAction(form: FormData): Promise<void> {
  const token = str(form, "token");
  const r = await backend<{ redirect: string }>(`/payments/sandbox/${encodeURIComponent(token)}`, { method: "POST", body: { outcome: str(form, "outcome") } });
  if (!r.ok) redirect(`/payments/sandbox/${encodeURIComponent(token)}?error=${encodeURIComponent(r.problem.detail)}`);
  redirect(r.data.redirect);
}
