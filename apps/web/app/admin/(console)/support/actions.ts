"use server";
import { revalidatePath } from "next/cache";
import { backendForm } from "@/lib/auth/backend";
import { fromProblem, str, type FormState } from "@/lib/auth/form";

/** Staff reply or internal note, with optional attachments (multipart, so it cannot go through the JSON mutate path). */
export async function staffReplyAction(_: FormState, form: FormData): Promise<FormState> {
  const id = str(form, "ticket");
  if (!/^[0-9a-z]{26}$/.test(id)) return { status: "error", message: "Unknown ticket." };
  const out = new FormData();
  out.set("message", str(form, "message"));
  out.set("internal", form.get("internal") === "1" ? "1" : "0");
  for (const f of form.getAll("files")) if (f instanceof File && f.size > 0) out.append("files[]", f);
  const r = await backendForm(`/staff/support/tickets/${id}/messages`, out, { auth: "staff" });
  if (!r.ok) return { ...fromProblem(r.problem), data: { message: str(form, "message"), at: Date.now() } };
  revalidatePath(`/admin/support/${id}`);
  return { status: "ok", message: form.get("internal") === "1" ? "Internal note added." : "Reply sent to the customer.", data: { at: Date.now() } };
}
