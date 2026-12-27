#!/usr/bin/env node
/* Browser check of the consent flow against a running site whose tracking settings are ON (test IDs, no real accounts).
   Usage: node consent-check.mjs <baseUrl> <out.json>   (needs @playwright/test and Chrome; set PW_MODULE to its path if needed)
   Every request to Google/Meta hosts is intercepted and ABORTED, so nothing leaves the machine; the script records which hosts the page tried to contact
   in each scenario and what the consent cookie and Consent Mode defaults looked like. */
import { createRequire } from "node:module";
import { writeFileSync } from "node:fs";
const require = createRequire((process.env.PW_MODULE ?? "/home/claude/nelsis-cloud/e2e") + "/");
const { chromium } = require("@playwright/test");
const [base, out] = process.argv.slice(2);
const AD = /googletagmanager|google-analytics|doubleclick|googleadservices|facebook\.(com|net)/;
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH ?? "/usr/bin/google-chrome", args: ["--no-sandbox"] });
const results = {};
async function scenario(name, fn) {
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  const hits = [];
  await page.route(AD, (r) => { hits.push(new URL(r.request().url()).hostname + new URL(r.request().url()).pathname); return r.abort(); });
  const info = await fn(page, ctx);
  results[name] = { adHostRequests: hits, ...info };
  await ctx.close();
}
const cookie = async (ctx) => (await ctx.cookies()).find((c) => c.name === "nc_consent")?.value ?? null;

await scenario("first_visit_no_choice", async (page, ctx) => {
  await page.goto(base); await page.waitForSelector('[data-testid="consent-dialog"]'); await page.waitForTimeout(1500);
  const btns = await page.$$eval('[data-testid="consent-reject"],[data-testid="consent-accept"]', (e) => e.map((x) => { const b = x.getBoundingClientRect(); return { id: x.dataset.testid, w: Math.round(b.width), h: Math.round(b.height), cls: x.className }; }));
  return { bannerShown: true, cookie: await cookie(ctx), rejectAndAcceptSameSize: btns.length === 2 && btns[0].w === btns[1].w && btns[0].h === btns[1].h && btns[0].cls === btns[1].cls, buttons: btns.map(({ id, w, h }) => ({ id, w, h })) };
});
await scenario("reject_all", async (page, ctx) => {
  await page.goto(base); await page.click('[data-testid="consent-reject"]'); await page.waitForTimeout(2000);
  await page.goto(base + "/pricing"); await page.waitForTimeout(1500);
  return { cookie: await cookie(ctx), bannerAfterReload: await page.locator('[data-testid="consent-dialog"]').count() };
});
await scenario("accept_all", async (page, ctx) => {
  await page.goto(base); await page.click('[data-testid="consent-accept"]'); await page.waitForTimeout(2500);
  const dl = await page.evaluate(() => (window.dataLayer ?? []).map((x) => Array.from(x).slice(0, 2).join(",")).filter((s) => s.startsWith("consent")));
  return { cookie: await cookie(ctx), consentModeCalls: dl, scriptsInjected: await page.$$eval("script[id^=nc-]", (s) => s.map((x) => x.id)) };
});
await scenario("analytics_only", async (page, ctx) => {
  await page.goto(base); await page.click('[data-testid="consent-customize"]'); await page.check('[data-testid="consent-analytics"]'); await page.click('[data-testid="consent-save"]'); await page.waitForTimeout(2500);
  return { cookie: await cookie(ctx), scriptsInjected: await page.$$eval("script[id^=nc-]", (s) => s.map((x) => x.id)), metaPixelObject: await page.evaluate(() => typeof window.fbq) };
});
await scenario("withdraw_after_accept", async (page, ctx) => {
  await page.goto(base); await page.click('[data-testid="consent-accept"]'); await page.waitForTimeout(1500);
  await page.click('[data-testid="consent-preferences"]'); await page.click('[data-testid="consent-reject"]'); await page.waitForLoadState("load"); await page.waitForTimeout(2000);
  return { cookie: await cookie(ctx), scriptsAfterWithdrawal: await page.$$eval("script[id^=nc-]", (s) => s.length), fbq: await page.evaluate(() => typeof window.fbq) };
});
await scenario("tampered_cookie", async (page, ctx) => {
  await ctx.addCookies([{ name: "nc_consent", value: "v1.a1.m1.x", url: base }]);
  await page.goto(base); await page.waitForTimeout(1500);
  return { bannerShown: (await page.locator('[data-testid="consent-dialog"]').count()) === 1 };
});
await browser.close();
writeFileSync(out, JSON.stringify({ generated_at: new Date().toISOString(), base, note: "Requests to ad hosts were aborted; nothing was sent to Google or Meta. IDs are test values.", results }, null, 2) + "\n");
console.log(JSON.stringify(results, null, 1));
