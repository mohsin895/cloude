import "server-only";
import { cache } from "react";
import { redirect } from "next/navigation";
import { backend } from "./backend";
import { readCookie, COOKIE } from "./cookies";
import type { Me, StaffMe } from "./types";

/* Who is signed in, resolved once per request. A rejected token (expired, idle, revoked) simply reads as
   "signed out"; the stale cookie is replaced at the next sign-in. */

export const getCustomer = cache(async (): Promise<Me | null> => {
  if (!(await readCookie(COOKIE.customer))) return null;
  const r = await backend<Me>("/auth/me", { auth: "customer" });
  return r.ok ? r.data : null;
});

export async function requireCustomer(next = "/account"): Promise<Me> {
  const me = await getCustomer();
  if (!me) redirect(`/login?next=${encodeURIComponent(next)}`);
  return me;
}

export const getStaff = cache(async (): Promise<StaffMe | null> => {
  if (!(await readCookie(COOKIE.staff))) return null;
  const r = await backend<StaffMe>("/staff/auth/me", { auth: "staff" });
  return r.ok ? r.data : null;
});

export async function requireStaff(permission?: string): Promise<StaffMe> {
  const me = await getStaff();
  if (!me) redirect("/admin/login");
  if (permission && !me.permissions.includes(permission)) redirect("/admin?denied=" + encodeURIComponent(permission));
  return me;
}

/**
 * Only allow same-site relative redirects after sign-in. Browsers strip tabs and line breaks from URLs and treat a
 * backslash as a slash, so "/\t/evil.example" or "/\\evil.example" would otherwise leave the site; parsing the value
 * against a dummy origin and requiring that origin back catches every such form.
 */
export function safeNext(next: unknown, fallback: string): string {
  const v = typeof next === "string" ? next : "";
  if (!v.startsWith("/") || v.startsWith("//") || v.length > 2048) return fallback;
  // eslint-disable-next-line no-control-regex
  if (/[\u0000-\u001f\u007f\\]/.test(v)) return fallback;
  try {
    const u = new URL(v, "http://site.invalid");
    if (u.origin !== "http://site.invalid") return fallback;
    return u.pathname + u.search + u.hash;
  } catch {
    return fallback;
  }
}

/**
 * Where to send the customer to pay. The API builds this from the gateway's answer; it is still checked here so a
 * hostile or broken gateway reply can never send someone to a script, data or other non-web address.
 */
export function paymentRedirect(url: unknown, fallback: string): string {
  if (typeof url !== "string") return fallback;
  if (url.startsWith("/")) return safeNext(url, fallback);
  try {
    const u = new URL(url);
    const local = u.hostname === "localhost" || u.hostname === "127.0.0.1";
    return u.protocol === "https:" || (local && u.protocol === "http:") ? u.toString() : fallback;
  } catch {
    return fallback;
  }
}
