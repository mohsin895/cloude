"use client";
import { useCallback, useEffect, useRef, useState } from "react";
import { usePathname } from "next/navigation";
import { CONSENT_COOKIE, CONSENT_MAX_AGE, TAG_PATTERNS, consentModeSignals, parseConsent, serializeConsent, type Consent } from "@/lib/consent";

/* Consent banner and tag loader.
   - Nothing from Google or Meta is requested before the visitor chooses. "Reject all" is the same size and weight as "Accept all".
   - Choices are saved in one first-party cookie (6 months) and can be changed any time from "Cookie preferences" in the footer.
   - Google Consent Mode v2 starts as denied and is updated on every choice. Tags load only for IDs that are configured AND have the expected shape.
   - Withdrawing consent stops further tracking and deletes the known tracking cookies; scripts already on the page stop being fed by it after a reload,
     so a reload is triggered when marketing/analytics consent is withdrawn.
   Tracking is off by default: with no IDs configured (or "enabled" off in settings) this component renders nothing at all. */

export type TrackingIds = { gtm_id: string | null; ga4_id: string | null; google_ads_id: string | null; meta_pixel_id: string | null };

declare global {
  interface Window { dataLayer?: unknown[][]; gtag?: (...a: unknown[]) => void; fbq?: ((...a: unknown[]) => void) & { callMethod?: unknown; queue?: unknown[]; loaded?: boolean; version?: string; push?: unknown }; _fbq?: unknown }
}

const OPEN_EVENT = "nc:open-consent";
export const openConsentPreferences = () => window.dispatchEvent(new Event(OPEN_EVENT));

function readCookie(): Consent | null {
  const m = document.cookie.split("; ").find((c) => c.startsWith(`${CONSENT_COOKIE}=`));
  return parseConsent(m?.slice(CONSENT_COOKIE.length + 1));
}
function writeCookie(c: Consent) {
  document.cookie = `${CONSENT_COOKIE}=${serializeConsent(c)}; Max-Age=${CONSENT_MAX_AGE}; Path=/; SameSite=Lax${location.protocol === "https:" ? "; Secure" : ""}`;
}
function clearTrackingCookies(analytics: boolean, marketing: boolean) {
  const names = [...(analytics ? ["_ga", "_gid", "_gat"] : []), ...(marketing ? ["_fbp", "_fbc", "_gcl_au", "_gcl_aw"] : [])];
  const host = location.hostname.split(".").slice(-2).join(".");
  for (const n of [...names, ...document.cookie.split("; ").map((c) => c.split("=")[0]).filter((c) => (analytics && c.startsWith("_ga_")))]) {
    for (const d of ["", `; Domain=${host}`, `; Domain=.${host}`]) document.cookie = `${n}=; Max-Age=0; Path=/${d}`;
  }
}

function ensureGtag() {
  window.dataLayer = window.dataLayer || [];
  if (!window.gtag) window.gtag = function gtag() { (window.dataLayer as unknown[]).push(arguments as unknown as unknown[]); };
}
function loadScript(src: string, id: string) {
  if (document.getElementById(id)) return;
  const s = document.createElement("script");
  s.id = id; s.async = true; s.src = src;
  document.head.appendChild(s);
}
function valid(ids: TrackingIds) {
  return {
    gtm: ids.gtm_id && TAG_PATTERNS.gtm_id.test(ids.gtm_id) ? ids.gtm_id : null,
    ga4: ids.ga4_id && TAG_PATTERNS.ga4_id.test(ids.ga4_id) ? ids.ga4_id : null,
    ads: ids.google_ads_id && TAG_PATTERNS.google_ads_id.test(ids.google_ads_id) ? ids.google_ads_id : null,
    meta: ids.meta_pixel_id && TAG_PATTERNS.meta_pixel_id.test(ids.meta_pixel_id) ? ids.meta_pixel_id : null,
  };
}

function applyConsent(ids: ReturnType<typeof valid>, c: Consent | null, first: boolean) {
  ensureGtag();
  const gtag = window.gtag!;
  if (first) gtag("consent", "default", { ...consentModeSignals(null), wait_for_update: 500 });
  if (c) gtag("consent", "update", consentModeSignals(c));
  if (!c) return;
  if (ids.gtm && (c.analytics || c.marketing)) {
    if (!document.getElementById("nc-gtm")) {
      window.dataLayer!.push([{ "gtm.start": Date.now(), event: "gtm.js" }] as unknown as unknown[]);
      loadScript(`https://www.googletagmanager.com/gtm.js?id=${encodeURIComponent(ids.gtm)}`, "nc-gtm");
    }
  } else if (!ids.gtm && (c.analytics || c.marketing) && (ids.ga4 || ids.ads)) {
    loadScript(`https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent((ids.ga4 ?? ids.ads)!)}`, "nc-gtag");
    if (!document.documentElement.dataset.ncGtag) {
      document.documentElement.dataset.ncGtag = "1";
      gtag("js", new Date());
    }
    if (c.analytics && ids.ga4) gtag("config", ids.ga4, { allow_google_signals: c.marketing, allow_ad_personalization_signals: c.marketing });
    if (c.marketing && ids.ads) gtag("config", ids.ads);
  }
  if (c.marketing && ids.meta && !window.fbq) {
    // Standard Meta Pixel bootstrap, loaded only after marketing consent.
    const f = function fbq(...a: unknown[]) { (f as unknown as { callMethod?: (...x: unknown[]) => void }).callMethod ? (f as unknown as { callMethod: (...x: unknown[]) => void }).callMethod(...a) : (f.queue as unknown[]).push(a); } as NonNullable<Window["fbq"]>;
    f.queue = []; f.loaded = true; f.version = "2.0"; f.push = f;
    window.fbq = f; window._fbq = f;
    loadScript("https://connect.facebook.net/en_US/fbevents.js", "nc-fbq");
    f("init", ids.meta);
    f("track", "PageView");
  }
}

export function ConsentManager({ ids }: { ids: TrackingIds }) {
  const v = valid(ids);
  const configured = Boolean(v.gtm || v.ga4 || v.ads || v.meta);
  const path = usePathname();
  const [consent, setConsent] = useState<Consent | null | undefined>(undefined); // undefined = not read yet (server render)
  const [open, setOpen] = useState(false);
  const [draft, setDraft] = useState<Consent>({ analytics: false, marketing: false });
  const first = useRef(true);
  const dialog = useRef<HTMLDivElement>(null);
  const hidden = !configured || path.startsWith("/admin");

  useEffect(() => { setConsent(readCookie()); }, []);
  useEffect(() => {
    if (hidden || consent === undefined) return;
    applyConsent(v, consent, first.current);
    first.current = false;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [hidden, consent, v.gtm, v.ga4, v.ads, v.meta]);
  useEffect(() => {
    const on = () => { setDraft(readCookie() ?? { analytics: false, marketing: false }); setOpen(true); };
    window.addEventListener(OPEN_EVENT, on);
    return () => window.removeEventListener(OPEN_EVENT, on);
  }, []);
  useEffect(() => {
    if (!open) return;
    dialog.current?.querySelector<HTMLElement>("button, input")?.focus();
    const key = (e: KeyboardEvent) => { if (e.key === "Escape") setOpen(false); };
    window.addEventListener("keydown", key);
    return () => window.removeEventListener("keydown", key);
  }, [open]);

  const save = useCallback((c: Consent) => {
    const before = readCookie();
    writeCookie(c);
    const withdrew = Boolean(before && ((before.analytics && !c.analytics) || (before.marketing && !c.marketing)));
    if (withdrew) clearTrackingCookies(Boolean(before?.analytics) && !c.analytics, Boolean(before?.marketing) && !c.marketing);
    setConsent(c); setOpen(false);
    if (withdrew) location.reload(); // scripts already loaded cannot be unloaded; a reload guarantees the withdrawn tags are gone
  }, []);

  if (hidden || consent === undefined) return null;
  const showBanner = consent === null && !open;
  if (!showBanner && !open) return null;

  const btn = "inline-flex h-11 min-w-[8.5rem] items-center justify-center rounded-md border border-line-strong bg-surface-raised px-4 type-label text-ink hover:bg-canvas-subtle focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2";
  return (
    <div ref={dialog} role="dialog" aria-modal="false" aria-labelledby="nc-consent-title" data-testid="consent-dialog"
      className="fixed inset-x-3 bottom-3 z-[var(--z-toast)] mx-auto max-w-[720px] rounded-lg border border-line bg-surface-raised p-5 elevation-lg">
      <h2 id="nc-consent-title" className="type-title-sm text-ink">Cookies and measurement</h2>
      <p className="type-body-sm mt-1 text-ink-muted">
        We use necessary cookies to run the site. With your permission we also use analytics (to see which pages help) and marketing cookies (to measure our advertising). Nothing optional loads until you choose, and you can change your mind any time from “Cookie preferences” in the footer.
      </p>
      {open ? (
        <fieldset className="mt-4 flex flex-col gap-3">
          <legend className="sr-only">Cookie categories</legend>
          <label className="flex items-start gap-3"><input type="checkbox" checked disabled className="mt-1" /><span><span className="type-label text-ink">Necessary</span><span className="type-body-sm block text-ink-muted">Sign-in, cart, security and your choices here. Always on.</span></span></label>
          <label className="flex items-start gap-3"><input type="checkbox" checked={draft.analytics} onChange={(e) => setDraft({ ...draft, analytics: e.target.checked })} className="mt-1" data-testid="consent-analytics" /><span><span className="type-label text-ink">Analytics</span><span className="type-body-sm block text-ink-muted">Google Analytics measures how the site is used so we can improve it.</span></span></label>
          <label className="flex items-start gap-3"><input type="checkbox" checked={draft.marketing} onChange={(e) => setDraft({ ...draft, marketing: e.target.checked })} className="mt-1" data-testid="consent-marketing" /><span><span className="type-label text-ink">Marketing</span><span className="type-body-sm block text-ink-muted">Google Ads and Meta measure whether our adverts lead to orders. When on, a completed order is also reported to them from our servers with hashed contact details.</span></span></label>
        </fieldset>
      ) : null}
      <div className="mt-4 flex flex-wrap gap-3">
        <button type="button" className={btn} onClick={() => save({ analytics: false, marketing: false })} data-testid="consent-reject">Reject all</button>
        <button type="button" className={btn} onClick={() => save({ analytics: true, marketing: true })} data-testid="consent-accept">Accept all</button>
        {open ? <button type="button" className={btn} onClick={() => save(draft)} data-testid="consent-save">Save choices</button> : <button type="button" className={btn} onClick={() => { setDraft({ analytics: false, marketing: false }); setOpen(true); }} data-testid="consent-customize">Choose</button>}
        {open && consent !== null ? <button type="button" className="type-label px-2 text-ink-muted hover:text-ink" onClick={() => setOpen(false)}>Close</button> : null}
      </div>
    </div>
  );
}

/** Footer link that reopens the preferences. Rendered even when tracking is off, so it only shows when there is something to choose. */
export function ConsentPreferencesLink({ enabled }: { enabled: boolean }) {
  if (!enabled) return null;
  return <button type="button" onClick={openConsentPreferences} className="type-body-sm text-ink-muted hover:text-ink" data-testid="consent-preferences">Cookie preferences</button>;
}

/** Fires the browser-side purchase for a PAID order (never for a redirect alone). `purchase_<orderId>` is the same event ID the server sends, so GA4/Meta de-duplicate. */
export function PurchaseEvent({ orderId, number, currency, minor, ids }: { orderId: string; number: string; currency: string; minor: number; ids: TrackingIds }) {
  useEffect(() => {
    const c = readCookie();
    if (!c || (!c.analytics && !c.marketing)) return;
    const key = `nc_purchase_${orderId}`;
    try { if (sessionStorage.getItem(key)) return; } catch { /* storage blocked: accept a possible duplicate, the platforms dedupe on event ID */ }
    const digits = new Intl.NumberFormat("en", { style: "currency", currency }).resolvedOptions().maximumFractionDigits ?? 2;
    const value = minor / 10 ** digits;
    const eventId = `purchase_${orderId}`;
    const t = window.setTimeout(() => {
      const val = valid(ids);
      if (c.analytics || c.marketing) { ensureGtag(); window.dataLayer!.push([{ event: "purchase", ecommerce: { transaction_id: number, value, currency }, event_id: eventId }] as unknown as unknown[]); }
      if (!val.gtm && c.analytics && val.ga4 && window.gtag) window.gtag("event", "purchase", { transaction_id: number, value, currency });
      if (c.marketing && val.meta && window.fbq) window.fbq("track", "Purchase", { value, currency }, { eventID: eventId });
      try { sessionStorage.setItem(key, "1"); } catch { /* ignore */ }
    }, 1500); // give the tags a moment to load after consent
    return () => window.clearTimeout(t);
  }, [orderId, number, currency, minor, ids]);
  return null;
}
