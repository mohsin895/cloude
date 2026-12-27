"use server";
import { revalidatePath } from "next/cache";
import { backend } from "@/lib/auth/backend";
import { fromProblem, type FormState } from "@/lib/auth/form";
import { getActiveOrg } from "@/lib/portal/org";

/* Customer hosting changes. The organisation comes from the session; the account id and sub-path are
   checked against strict patterns. Each change carries an Idempotency-Key minted once by the form. */

const ID = /^[0-9a-z]{26}$/;
const SUB = /^(databases|databases\/[a-z0-9_]{1,64}|ftp|ftp\/[A-Za-z0-9._@-]{1,100}|dns|dns\/delete|ssl|ssl\/auto|backups|password|refresh|sso|sub-accounts|sub-accounts\/[0-9a-z]{26}\/(suspend|unsuspend|terminate))$/;

export async function hostingMutate(account: string, sub: string, method: "POST" | "DELETE", body: Record<string, unknown>, key: string): Promise<FormState> {
  const active = await getActiveOrg();
  if (!active) return { status: "error", message: "Sign in again." };
  if (!ID.test(account) || !SUB.test(sub)) return { status: "error", message: "Invalid request." };
  const res = await backend<Record<string, unknown>>(`/organizations/${active.org.id}/hosting/${account}/${sub}`, {
    auth: "customer", method, body, headers: { "Idempotency-Key": key.replace(/[^A-Za-z0-9_-]/g, "").slice(0, 100) || crypto.randomUUID() },
  });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath(`/account/hosting/${account}`);
  const data = (res.data ?? {}) as Record<string, unknown>;
  if (sub === "sso" && typeof data.url === "string") return { status: "ok", message: "Opening your control panel…", data };
  return { status: "ok", message: "Sent to the control panel. This page updates when it is done.", data };
}
