"use server";
import { revalidatePath } from "next/cache";
import { backend } from "@/lib/auth/backend";
import { fromProblem, type FormState } from "@/lib/auth/form";

/* One mutation path for every catalog admin form. Only /staff/catalog/* can be reached and the API
   checks the staff member's permission on each call; this action only forwards with their session. */
export async function catalogMutate(path: string, method: "POST" | "PUT" | "PATCH" | "DELETE", body?: unknown, refresh?: string): Promise<FormState> {
  return staffMutate("catalog", path, method, body, refresh);
}

export type StaffArea = "catalog" | "orders" | "payment-gateways" | "payments" | "billing" | "hosting" | "compute" | "domains" | "email" | "support" | "chat" | "status" | "notifications" | "knowledge" | "ai" | "mgmt" | "integrations";
const AREA_PAGE: Record<StaffArea, string> = { catalog: "/admin/catalog", orders: "/admin/orders", "payment-gateways": "/admin/settings/payments", payments: "/admin/payments", billing: "/admin/billing", hosting: "/admin/hosting", compute: "/admin/compute", domains: "/admin/domains", email: "/admin/email", support: "/admin/support", chat: "/admin/chat", status: "/admin/status", notifications: "/admin/notifications", knowledge: "/admin/knowledge", ai: "/admin/ai", mgmt: "/admin", integrations: "/admin/integrations" };

/** Same, for the order console and payment settings. The area is fixed to a short allow-list. */
export async function staffMutate(area: StaffArea, path: string, method: "POST" | "PUT" | "PATCH" | "DELETE", body?: unknown, refresh?: string, idempotencyKey?: string): Promise<FormState> {
  if (!(area in AREA_PAGE) || !/^[a-z0-9_-]+(\.[a-z0-9_-]+)*(\/[a-z0-9_-]+(\.[a-z0-9_-]+)*)*$/.test(path)) return { status: "error", message: "Invalid request." };
  const key = idempotencyKey?.replace(/[^A-Za-z0-9_-]/g, "").slice(0, 100);
  const res = await backend<Record<string, unknown>>(`/staff/${area}/${path}`, { auth: "staff", method, body, headers: key ? { "Idempotency-Key": key } : undefined });
  if (!res.ok) return fromProblem(res.problem);
  revalidatePath(refresh ?? AREA_PAGE[area], "layout");
  const warning = (res.meta as Record<string, unknown> | undefined)?.warning;
  return { status: "ok", message: typeof warning === "string" ? warning : method === "DELETE" ? "Deleted." : "Saved.", data: (res.data ?? {}) as Record<string, unknown> };
}
