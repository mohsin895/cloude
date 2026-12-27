"use server";
import { backend } from "@/lib/auth/backend";
import { fromProblem, type FormState } from "@/lib/auth/form";

/** Reveal (or rotate) a server's webhook secret for installing hook scripts. Both are audited by the API. */
export async function webhookSecret(server: string, rotate: boolean): Promise<FormState> {
  if (!/^[0-9a-z]{26}$/.test(server)) return { status: "error", message: "Invalid server." };
  const r = await backend<{ url: string; secret: string }>(`/staff/hosting/servers/${server}/webhook`, { auth: "staff", method: rotate ? "POST" : "GET" });
  if (!r.ok) return fromProblem(r.problem);
  return { status: "ok", message: rotate ? "A new secret was generated. Update the hook scripts on the server." : "Shown once; keep it in the server’s hook configuration.", data: r.data };
}
