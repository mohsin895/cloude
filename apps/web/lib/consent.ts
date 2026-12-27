/* Cookie consent state, shared by the browser banner and the server action that places an order.
   Stored in one first-party cookie, `nc_consent`, as `v1.a1.m0` (analytics yes, marketing no). Strictly necessary cookies need no consent and
   are not listed. No cookie means "not asked yet", which is treated as "no" everywhere: nothing is loaded or sent until the visitor chooses. */

export const CONSENT_COOKIE = "nc_consent";
export const CONSENT_VERSION = "v1";
export const CONSENT_MAX_AGE = 60 * 60 * 24 * 180; // 6 months, then ask again

export type Consent = { analytics: boolean; marketing: boolean };

export function parseConsent(raw: string | null | undefined): Consent | null {
  const m = /^v1\.a([01])\.m([01])$/.exec(raw ?? "");
  return m ? { analytics: m[1] === "1", marketing: m[2] === "1" } : null;
}

export function serializeConsent(c: Consent): string {
  return `${CONSENT_VERSION}.a${c.analytics ? 1 : 0}.m${c.marketing ? 1 : 0}`;
}

/** Google Consent Mode v2 signals for a choice. Everything is "denied" until the visitor decides. */
export function consentModeSignals(c: Consent | null): Record<string, "granted" | "denied"> {
  const a = c?.analytics ? "granted" : "denied";
  const m = c?.marketing ? "granted" : "denied";
  return { ad_storage: m, ad_user_data: m, ad_personalization: m, analytics_storage: a, functionality_storage: "denied", personalization_storage: "denied", security_storage: "granted" };
}

/** `_ga` is `GA1.<n>.<random>.<timestamp>`; the Measurement Protocol client_id is the last two parts. */
export function gaClientId(cookie: string | undefined): string | null {
  const m = /^GA\d\.\d+\.(\d{1,12}\.\d{1,12})$/.exec(cookie ?? "");
  return m ? m[1] : null;
}

/** Tag IDs are only used when they have the expected shape, so a typo in settings can never inject script URLs. */
export const TAG_PATTERNS = {
  gtm_id: /^GTM-[A-Z0-9]{4,12}$/,
  ga4_id: /^G-[A-Z0-9]{6,14}$/,
  google_ads_id: /^AW-\d{6,14}$/,
  meta_pixel_id: /^\d{8,20}$/,
} as const;
