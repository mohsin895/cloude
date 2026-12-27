#!/usr/bin/env node
/* Lighthouse runner. Usage: node lighthouse.mjs <baseUrl> <out.json> [runs=3] [mobile|desktop]
   Needs `lighthouse` and `chrome-launcher` installed (npm i -g or in NODE_PATH) and a Chrome binary (CHROME_PATH).
   Reports the median of N runs per page for performance score, LCP, CLS, TBT, FCP, Speed Index, transfer size.
   Lab data on one machine with a shared CPU: use it to compare builds, not as a promise about real users (field data = CrUX / RUM). */
import { createRequire } from "node:module";
import { writeFileSync } from "node:fs";
const require = createRequire(process.env.LT_DIR ? process.env.LT_DIR + "/" : import.meta.url);
const lighthouse = (await import(require.resolve("lighthouse"))).default;
const chromeLauncher = await import(require.resolve("chrome-launcher"));
const [base, out, runsArg, form = "mobile"] = process.argv.slice(2);
const runs = Number(runsArg ?? 3);
const pages = ["/", "/pricing", "/domains", "/domains/tld/com", "/blog/vps-vs-vds-which-to-choose", "/faq"];
const med = (a) => { const s = [...a].sort((x, y) => x - y); return s[Math.floor(s.length / 2)]; };
const chrome = await chromeLauncher.launch({ chromePath: process.env.CHROME_PATH, chromeFlags: ["--headless=new", "--no-sandbox", "--disable-gpu"] });
const results = [];
for (const p of pages) {
  const rs = [];
  for (let i = 0; i < runs; i++) {
    const r = await lighthouse(base + p, { port: chrome.port, output: "json", logLevel: "error", onlyCategories: ["performance", "accessibility", "best-practices", "seo"], formFactor: form, screenEmulation: form === "desktop" ? { mobile: false, width: 1350, height: 940, deviceScaleFactor: 1, disabled: false } : undefined, throttlingMethod: "simulate" });
    const a = r.lhr.audits, c = r.lhr.categories;
    rs.push({ perf: Math.round(c.performance.score * 100), a11y: Math.round(c.accessibility.score * 100), bp: Math.round(c["best-practices"].score * 100), seo: Math.round(c.seo.score * 100), lcp: a["largest-contentful-paint"].numericValue, cls: a["cumulative-layout-shift"].numericValue, tbt: a["total-blocking-time"].numericValue, fcp: a["first-contentful-paint"].numericValue, si: a["speed-index"].numericValue, bytes: a["total-byte-weight"].numericValue, failed: Object.values(a).filter((x) => x.score === 0 && x.scoreDisplayMode !== "notApplicable").map((x) => x.id).slice(0, 8) });
  }
  const m = (k) => med(rs.map((x) => x[k]));
  results.push({ page: p, runs, perf: m("perf"), a11y: m("a11y"), best_practices: m("bp"), seo: m("seo"), lcp_ms: Math.round(m("lcp")), cls: Number(m("cls").toFixed(3)), tbt_ms: Math.round(m("tbt")), fcp_ms: Math.round(m("fcp")), speed_index_ms: Math.round(m("si")), transfer_kb: Math.round(m("bytes") / 1024), failed_audits_last_run: rs.at(-1).failed });
  console.log(p, JSON.stringify(results.at(-1)));
}
await chrome.kill();
writeFileSync(out, JSON.stringify({ generated_at: new Date().toISOString(), form_factor: form, throttling: "simulated (Lighthouse default: 4x CPU slowdown, slow 4G for mobile)", host: "shared sandbox, 2 vCPU, API on same host", base, results }, null, 2) + "\n");
