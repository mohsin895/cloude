"use server";
import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { fromProblem, type FormState } from "@/lib/auth/form";
import { getActiveOrg, portal } from "@/lib/portal/org";

/* One guarded server action for the developer portal. The organisation always comes from the server-side
   active organisation (never from the browser), the path is limited to developer routes, and the API
   re-checks the permission and that the caller is in an interactive session. */
const SAFE = /^developer\/[a-z0-9_-]+(\/[a-z0-9_-]+)*$/;

export async function developerMutate(path: string, method: "POST" | "PATCH" | "DELETE", body?: unknown): Promise<FormState> {
  const a = await getActiveOrg();
  if (!a) redirect("/account/organizations");
  if (!SAFE.test(path)) return { status: "error", message: "Invalid request." };
  const r = await portal<Record<string, unknown>>(a.org.id, path, { method, body });
  if (!r.ok) return fromProblem(r.problem);
  revalidatePath("/account/developer", "layout");
  revalidatePath("/account/api");
  return { status: "ok", message: method === "DELETE" ? "Done." : "Saved.", data: (r.data ?? {}) as Record<string, unknown> };
}
