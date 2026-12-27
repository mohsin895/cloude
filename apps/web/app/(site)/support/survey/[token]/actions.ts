"use server";
import { backend } from "@/lib/auth/backend";
import { fromProblem, str, type FormState } from "@/lib/auth/form";

export async function submitSurveyAction(_: FormState, form: FormData): Promise<FormState> {
  const token = str(form, "token");
  const rating = Number(str(form, "rating"));
  if (!/^[A-Za-z0-9_-]{20,100}$/.test(token) || !(rating >= 1 && rating <= 5)) return { status: "error", message: "Choose a rating from 1 to 5." };
  const r = await backend(`/support/survey/${token}`, { auth: null, method: "POST", body: { rating, comment: str(form, "comment") || undefined } });
  return r.ok ? { status: "ok", message: "Thank you. Your feedback helps us improve." } : fromProblem(r.problem);
}
