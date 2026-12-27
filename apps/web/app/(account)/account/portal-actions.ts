"use server";
import { revalidatePath } from "next/cache";
import { cookies } from "next/headers";
import { redirect } from "next/navigation";
import { backend } from "@/lib/auth/backend";
import { fromProblem, str, type FormState } from "@/lib/auth/form";
import { getActiveOrg, ORG_COOKIE, portal, portalForm } from "@/lib/portal/org";

/* Server actions for the customer portal. The organisation id always comes from the server-side
   active organisation, never from the form, and the API re-checks every permission. */

async function org(): Promise<string> {
  const a = await getActiveOrg();
  if (!a) redirect("/account/organizations");
  return a.org.id;
}

export async function switchOrganizationAction(form: FormData): Promise<void> {
  const id = str(form, "organization");
  const list = await backend<{ id: string }[]>("/organizations", { auth: "customer" });
  if (list.ok && list.data.some((o) => o.id === id)) {
    (await cookies()).set(ORG_COOKIE, id, { httpOnly: true, sameSite: "lax", path: "/", secure: process.env.NODE_ENV === "production", maxAge: 60 * 60 * 24 * 365 });
  }
  redirect("/account");
}

export async function powerAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "service");
  const r = await portal<{ message: string }>(await org(), `services/${id}/actions`, { method: "POST", body: { operation: str(form, "operation") } });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/service/${id}`);
  return { status: "ok", message: r.data.message };
}

export async function cancelServiceAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "service");
  const withdraw = str(form, "withdraw") === "1";
  const r = await portal(await org(), `services/${id}/cancellation`, withdraw ? { method: "DELETE" } : { method: "POST", body: { reason: str(form, "reason") || undefined } });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/service/${id}`);
  return { status: "ok", message: withdraw ? "Cancellation withdrawn. The service will renew as usual." : "Cancellation scheduled for the end of the paid period." };
}

export async function subscriptionAutoRenewAction(form: FormData): Promise<void> {
  await portal(await org(), `billing/subscriptions/${str(form, "subscription")}`, { method: "PATCH", body: { auto_renew: str(form, "auto_renew") === "1" } });
  revalidatePath("/account/billing/subscriptions");
}

export async function domainAutoRenewAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "domain");
  const r = await portal(await org(), `domains/${id}`, { method: "PATCH", body: { auto_renew: str(form, "auto_renew") === "1" } });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/domains/${id}`);
  return { status: "ok", message: str(form, "auto_renew") === "1" ? "Auto-renew turned on." : "Auto-renew turned off. Renew before the expiry date to keep the domain." };
}

export async function saveDnsRecordAction(_: FormState, form: FormData): Promise<FormState> {
  const zone = str(form, "zone");
  const record = str(form, "record");
  const body = {
    type: str(form, "type"), name: str(form, "name") || "@", content: str(form, "content"),
    ttl: Number(str(form, "ttl")) || 3600, priority: str(form, "priority") === "" ? null : Number(str(form, "priority")),
  };
  const r = await portal(await org(), `dns/zones/${zone}/records${record ? `/${record}` : ""}`, { method: record ? "PATCH" : "POST", body });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/dns/${zone}`);
  return { status: "ok", message: record ? "Record updated." : "Record added." };
}

export async function deleteDnsRecordAction(_: FormState, form: FormData): Promise<FormState> {
  const zone = str(form, "zone");
  const r = await portal(await org(), `dns/zones/${zone}/records/${str(form, "record")}`, { method: "DELETE" });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/dns/${zone}`);
  return { status: "ok", message: "Record deleted." };
}

/** Copies the text fields and any chosen files into one multipart body for the API. */
function multipart(form: FormData, fields: string[]): FormData {
  const out = new FormData();
  for (const f of fields) { const v = str(form, f); if (v) out.set(f, v); }
  for (const file of form.getAll("files")) if (file instanceof File && file.size > 0) out.append("files[]", file);
  return out;
}

export async function createTicketAction(_: FormState, form: FormData): Promise<FormState> {
  const fields = ["subject", "department_id", "category_id", "priority", "service_id", "message"];
  const r = await portalForm<{ id: string }>(await org(), "support/tickets", multipart(form, fields));
  // On failure the submitted text comes back so the form can show it again (React resets forms after an action).
  if (!r.ok) return { ...fromProblem(r.problem), data: { ...Object.fromEntries(fields.map((f) => [f, str(form, f)])), at: Date.now() } };
  redirect(`/account/support/${r.data.id}?created=1`);
}

export async function replyTicketAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "ticket");
  const r = await portalForm(await org(), `support/tickets/${id}/replies`, multipart(form, ["message"]));
  if (!r.ok) return { ...fromProblem(r.problem), data: { message: str(form, "message"), at: Date.now() } };
  revalidatePath(`/account/support/${id}`);
  return { status: "ok", message: "Reply sent." };
}

export async function ticketSurveyAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "ticket");
  const rating = Number(str(form, "rating"));
  if (!(rating >= 1 && rating <= 5)) return { status: "error", message: "Choose a rating from 1 to 5.", fieldErrors: { rating: "Choose a rating." } };
  const r = await portal(await org(), `support/tickets/${id}/survey`, { method: "POST", body: { rating, comment: str(form, "comment") || undefined } });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath(`/account/support/${id}`);
  return { status: "ok", message: "Thank you for the feedback." };
}

export async function closeTicketAction(form: FormData): Promise<void> {
  const id = str(form, "ticket");
  await portal(await org(), `support/tickets/${id}/close`, { method: "POST" });
  revalidatePath(`/account/support/${id}`);
}

export async function quoteDecisionAction(form: FormData): Promise<void> {
  await portal(await org(), `quotes/${str(form, "quote")}/decision`, { method: "POST", body: { decision: str(form, "decision") } });
  revalidatePath("/account/quotes");
}

/* Accept or decline a quotation our team sent. The API re-checks billing.manage, that the quotation belongs to this
   organisation, that it is still open and that it has not expired. */
export async function quotationRespondAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "quotation");
  const accept = str(form, "decision") === "accept";
  const r = await portal(await org(), `quotations/${id}/respond`, { method: "POST", body: { accept } });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/quotations");
  revalidatePath(`/account/quotations/${id}`);
  return { status: "ok", message: accept ? "Accepted. Our team will invoice you; nothing is charged by accepting." : "Declined. Thank you for letting us know." };
}
