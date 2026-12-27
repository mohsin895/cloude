import { expect, test } from "@playwright/test";

/* Black-box check of what the production build of the website actually sends. */

const PAGES = ["/", "/pricing", "/login", "/account", "/admin"];

for (const path of PAGES) {
  test(`security headers are present on ${path}`, async ({ request }) => {
    const r = await request.get(path, { maxRedirects: 0 });
    const h = r.headers();
    expect(h["x-content-type-options"]).toBe("nosniff");
    expect(h["x-frame-options"]).toBe("DENY");
    expect(h["referrer-policy"]).toBe("strict-origin-when-cross-origin");
    expect(h["cross-origin-opener-policy"]).toBe("same-origin");
    expect(h["permissions-policy"]).toContain("camera=()");
    expect(h["x-powered-by"]).toBeUndefined();
    const csp = h["content-security-policy"];
    expect(csp).toContain("frame-ancestors 'none'");
    expect(csp).toContain("object-src 'none'");
    expect(csp).toContain("base-uri 'self'");
    expect(csp).toContain("default-src 'self'");
    // No advertising or analytics host is allowed unless the deployment opts in (NELSIS_CSP_ADS=1).
    expect(csp).not.toMatch(/googletagmanager|google-analytics|facebook|doubleclick/);
  });
}

test("account and admin pages are never cached by shared caches", async ({ request }) => {
  for (const path of ["/account", "/admin", "/login"]) {
    const r = await request.get(path, { maxRedirects: 0 });
    expect(r.headers()["cache-control"] ?? "").toMatch(/no-store|private/);
  }
});

test("no tracking script is requested and no consent banner shows while tracking is switched off", async ({ page }) => {
  const external: string[] = [];
  page.on("request", (q) => { const u = new URL(q.url()); if (!["localhost", "127.0.0.1"].includes(u.hostname)) external.push(u.hostname); });
  await page.goto("/");
  await page.waitForLoadState("networkidle");
  expect(external.filter((h) => /google|facebook|doubleclick|gtag/.test(h))).toEqual([]);
  await expect(page.getByTestId("consent-dialog")).toHaveCount(0);
  await expect(page.getByTestId("consent-preferences")).toHaveCount(0);
});

test("the sitemap does not list noindex or private URLs, and robots.txt blocks private areas", async ({ request }) => {
  const sm = await (await request.get("/sitemap.xml")).text();
  for (const p of ["/admin", "/account", "/cart", "/checkout", "/design-system", "/login"]) expect(sm).not.toContain(`localhost:3000${p}<`);
  const robots = await (await request.get("/robots.txt")).text();
  expect(robots).toMatch(/Disallow: \/(admin|account)|^Disallow: \/\s*$/m); // production lists private paths; non-production blocks everything
});
