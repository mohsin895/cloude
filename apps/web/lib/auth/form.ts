import type { Problem } from "./types";

/* Uniform Server Action results for forms. */
export type FormState = {
  status: "idle" | "ok" | "error";
  message?: string;
  fieldErrors?: Record<string, string>;
  data?: Record<string, unknown>;
};

export const idle: FormState = { status: "idle" };

export function fromProblem(p: Problem): FormState {
  const fieldErrors: Record<string, string> = {};
  for (const [k, v] of Object.entries(p.errors ?? {})) fieldErrors[k.replace(/\.\d+$/, "")] = v[0];
  let message = p.detail;
  if (p.code === "validation.failed") message = "Please check the highlighted fields.";
  if (p.retry_after_seconds && p.status === 429) message += ` Try again in ${Math.ceil(p.retry_after_seconds / 60)} minute${p.retry_after_seconds > 60 ? "s" : ""}.`;
  return { status: "error", message, fieldErrors };
}

export function str(form: FormData, key: string): string {
  return String(form.get(key) ?? "").trim();
}
