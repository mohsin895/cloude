import "server-only";
import { cache } from "react";
import { cookies } from "next/headers";
import { backend, backendForm, type BackendResult } from "@/lib/auth/backend";
import type { OrgDetail, OrgSummary } from "@/lib/auth/types";

/* The organisation the customer is working in. Every portal page reads its data through it, and the
   API re-checks membership and role permissions on every call, so this cookie only picks a context:
   it can never widen access. */

export const ORG_COOKIE = "ncl_org";

export type ActiveOrg = { org: OrgDetail; all: OrgSummary[]; can: (permission: string) => boolean };

export const getActiveOrg = cache(async (): Promise<ActiveOrg | null> => {
  const list = await backend<OrgSummary[]>("/organizations", { auth: "customer" });
  if (!list.ok || list.data.length === 0) return null;
  const wanted = (await cookies()).get(ORG_COOKIE)?.value;
  const pick = list.data.find((o) => o.id === wanted) ?? list.data[0];
  const detail = await backend<OrgDetail>(`/organizations/${pick.id}`, { auth: "customer" });
  if (!detail.ok) return null;
  return { org: detail.data, all: list.data, can: (p) => detail.data.permissions.includes(p) };
});

type Query = Record<string, string | number | boolean | string[] | undefined | null>;

export function qs(query: Query = {}): string {
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries(query)) {
    if (v === undefined || v === null || v === "" || v === false) continue;
    if (Array.isArray(v)) v.forEach((x) => p.append(`${k}[]`, x));
    else p.set(k, String(v));
  }
  const s = p.toString();
  return s ? `?${s}` : "";
}

/** GET/POST against /organizations/{active}/… with the customer's session. */
export async function portal<T>(orgId: string, path: string, opts: { query?: Query; method?: "GET" | "POST" | "PATCH" | "DELETE"; body?: unknown } = {}): Promise<BackendResult<T>> {
  return backend<T>(`/organizations/${orgId}/${path}${qs(opts.query)}`, { auth: "customer", method: opts.method, body: opts.body });
}

/** Search params from a page as plain strings (first value wins). */
export function params(sp: Record<string, string | string[] | undefined>, keys: string[]): Record<string, string> {
  const out: Record<string, string> = {};
  for (const k of keys) {
    const v = sp[k];
    const s = Array.isArray(v) ? v[0] : v;
    if (s) out[k] = s;
  }
  return out;
}

export async function portalForm<T>(orgId: string, path: string, form: FormData): Promise<BackendResult<T>> {
  return backendForm<T>(`/organizations/${orgId}/${path}`, form, { auth: "customer" });
}
