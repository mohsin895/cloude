import { describe, expect, it } from "vitest";
import { TAG_PATTERNS, consentModeSignals, gaClientId, parseConsent, serializeConsent } from "@/lib/consent";
import { contentSecurityPolicy, securityHeaders } from "@/lib/security-headers";

describe("consent cookie", () => {
  it("round-trips every combination", () => {
    for (const analytics of [true, false]) for (const marketing of [true, false]) expect(parseConsent(serializeConsent({ analytics, marketing }))).toEqual({ analytics, marketing });
  });
  it("treats anything unexpected as 'not asked yet', never as consent", () => {
    for (const bad of [undefined, null, "", "v1", "v1.a1", "v1.a2.m1", "v2.a1.m1", "a1.m1", "v1.a1.m1;x", "v1.a1.m1.m1", "true", "<script>"]) expect(parseConsent(bad as string)).toBeNull();
  });
});

describe("Consent Mode v2", () => {
  it("denies everything optional until the visitor chooses", () => {
    const s = consentModeSignals(null);
    expect([s.ad_storage, s.ad_user_data, s.ad_personalization, s.analytics_storage]).toEqual(["denied", "denied", "denied", "denied"]);
  });
  it("grants only what was chosen", () => {
    expect(consentModeSignals({ analytics: true, marketing: false })).toMatchObject({ analytics_storage: "granted", ad_storage: "denied", ad_user_data: "denied", ad_personalization: "denied" });
    expect(consentModeSignals({ analytics: false, marketing: true })).toMatchObject({ analytics_storage: "denied", ad_storage: "granted", ad_user_data: "granted", ad_personalization: "granted" });
  });
});

describe("identifiers", () => {
  it("extracts the GA client id from _ga and rejects anything else", () => {
    expect(gaClientId("GA1.1.1234567890.1700000000")).toBe("1234567890.1700000000");
    for (const bad of [undefined, "", "GA1.1.abc.def", "GA1.1.1.2.3", "1234567890.1700000000", "GA1.1.1234567890.1700000000; x=1"]) expect(gaClientId(bad as string)).toBeNull();
  });
  it("tag ID patterns accept real shapes and reject script-injection attempts", () => {
    expect(TAG_PATTERNS.gtm_id.test("GTM-ABC1234")).toBe(true);
    expect(TAG_PATTERNS.ga4_id.test("G-ABCDEF1234")).toBe(true);
    expect(TAG_PATTERNS.google_ads_id.test("AW-123456789")).toBe(true);
    expect(TAG_PATTERNS.meta_pixel_id.test("123456789012345")).toBe(true);
    for (const bad of ["GTM-<script>", "G-ABC&x=1", "AW-1;alert(1)", "12345\n6789", "https://evil.test/x.js"]) for (const re of Object.values(TAG_PATTERNS)) expect(re.test(bad)).toBe(false);
  });
});

describe("content security policy", () => {
  const dir = (p: string, name: string) => p.split("; ").find((d) => d.startsWith(`${name} `)) ?? "";
  it("allows no ad or analytics host by default", () => {
    const p = contentSecurityPolicy({});
    for (const host of ["googletagmanager", "google-analytics", "facebook", "doubleclick"]) expect(p).not.toContain(host);
    expect(dir(p, "frame-src")).toBe("frame-src 'none'");
  });
  it("opens exactly the ad hosts when the deployment opts in, and never wildcards scripts", () => {
    const p = contentSecurityPolicy({ ads: true });
    expect(dir(p, "script-src")).toContain("https://www.googletagmanager.com");
    expect(dir(p, "script-src")).toContain("https://connect.facebook.net");
    expect(dir(p, "script-src")).not.toMatch(/\s\*(\s|$)|https:(\s|$)/);
    expect(dir(p, "default-src")).toBe("default-src 'self'");
  });
  it("keeps the framing, object, base and form restrictions in every variant", () => {
    for (const o of [{}, { ads: true }, { dev: true }, { cdn: "https://cdn.example.test" }]) {
      const p = contentSecurityPolicy(o);
      expect(dir(p, "frame-ancestors")).toBe("frame-ancestors 'none'");
      expect(dir(p, "object-src")).toBe("object-src 'none'");
      expect(dir(p, "base-uri")).toBe("base-uri 'self'");
      expect(dir(p, "form-action")).toBe("form-action 'self'");
    }
  });
  it("only dev gets eval and websockets; production gets HSTS and upgrade-insecure-requests", () => {
    expect(contentSecurityPolicy({})).not.toContain("unsafe-eval");
    expect(contentSecurityPolicy({ dev: true })).toContain("unsafe-eval");
    const keys = (o: object) => securityHeaders(o).map((h) => h.key);
    expect(keys({})).toContain("Strict-Transport-Security");
    expect(keys({ dev: true })).not.toContain("Strict-Transport-Security");
    expect(contentSecurityPolicy({})).toContain("upgrade-insecure-requests");
  });
});
