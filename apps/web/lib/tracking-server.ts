import "server-only";
import { cookies } from "next/headers";
import { CONSENT_COOKIE, gaClientId, parseConsent } from "@/lib/consent";

/** What checkout tells the API so it can report the sale server-side. Only what the visitor agreed to is included; no cookie, no tracking object. */
export async function trackingFromCookies(sourceUrl?: string): Promise<Record<string, unknown> | undefined> {
  const jar = await cookies();
  const consent = parseConsent(jar.get(CONSENT_COOKIE)?.value);
  if (!consent || (!consent.analytics && !consent.marketing)) return consent ? { consent } : undefined;
  const t: Record<string, unknown> = { consent };
  if (consent.analytics) {
    const id = gaClientId(jar.get("_ga")?.value);
    if (id) t.ga_client_id = id;
  }
  if (consent.marketing) {
    const fbp = jar.get("_fbp")?.value;
    const fbc = jar.get("_fbc")?.value;
    if (fbp && /^fb\.\d\.\d{10,13}\.\d{1,20}$/.test(fbp)) t.fbp = fbp;
    if (fbc && /^fb\.\d\.\d{10,13}\.[A-Za-z0-9_-]{1,200}$/.test(fbc)) t.fbc = fbc;
  }
  if (sourceUrl && /^https?:\/\//.test(sourceUrl)) t.source_url = sourceUrl.slice(0, 500);
  return t;
}
