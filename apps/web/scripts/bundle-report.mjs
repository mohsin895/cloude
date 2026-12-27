#!/usr/bin/env node
/* Bundle report. Usage: node scripts/bundle-report.mjs <baseUrl> [out.json]
   Measures, for a RUNNING production server (next start), the JavaScript each route really ships: it fetches the HTML, collects every
   <script src> (and preloaded chunk), reads the files from .next/static and sums raw and gzip bytes. Also reports total build output and the largest chunks.
   Numbers are exact for this build; they are not a substitute for field measurement. */
import { readFileSync, readdirSync, statSync, writeFileSync } from "node:fs";
import { gzipSync } from "node:zlib";
import { join } from "node:path";

const base = (process.argv[2] ?? "http://localhost:3100").replace(/\/$/, "");
const out = process.argv[3];
const routes = ["/", "/pricing", "/domains", "/domains/tld/com", "/blog", "/blog/vps-vs-vds-which-to-choose", "/faq", "/login", "/checkout", "/legal/privacy-policy"];
const staticDir = ".next/static";

function walk(d) { return readdirSync(d).flatMap((f) => { const p = join(d, f); return statSync(p).isDirectory() ? walk(p) : [p]; }); }
const files = walk(staticDir).filter((f) => f.endsWith(".js"));
const size = (f) => { const b = readFileSync(f); return { raw: b.length, gzip: gzipSync(b, { level: 9 }).length }; };
const cache = new Map();
const sizeOf = (f) => (cache.has(f) ? cache.get(f) : (cache.set(f, size(f)), cache.get(f)));

const total = files.reduce((a, f) => { const s = sizeOf(f); return { raw: a.raw + s.raw, gzip: a.gzip + s.gzip }; }, { raw: 0, gzip: 0 });
const top = files.map((f) => ({ file: f.replace(".next/static/", ""), ...sizeOf(f) })).sort((a, b) => b.gzip - a.gzip).slice(0, 12);

const perRoute = [];
for (const r of routes) {
  const res = await fetch(base + r, { redirect: "manual" });
  if (res.status !== 200) { perRoute.push({ route: r, status: res.status }); continue; }
  const html = await res.text();
  const srcs = [...new Set([...html.matchAll(/(?:src|href)="(\/_next\/static\/[^"?]+\.js)(?:\?[^"]*)?"/g)].map((m) => m[1]))];
  const sizes = srcs.map((s) => { const f = join(".next", decodeURIComponent(s.replace("/_next/", ""))); try { return { s, ...sizeOf(f) }; } catch { return null; } }).filter(Boolean);
  perRoute.push({ route: r, status: 200, html_bytes: Buffer.byteLength(html), scripts: sizes.length, js_raw: sizes.reduce((a, x) => a + x.raw, 0), js_gzip: sizes.reduce((a, x) => a + x.gzip, 0), three_js: sizes.some((x) => /three/i.test(x.s)) });
}
const result = { generated_at: new Date().toISOString(), base, static_js_files: files.length, static_js_total: total, largest_chunks_gzip: top, routes: perRoute };
if (out) writeFileSync(out, JSON.stringify(result, null, 2) + "\n");
const kb = (n) => (n / 1024).toFixed(1) + " kB";
console.log(`static JS: ${files.length} files, ${kb(total.raw)} raw, ${kb(total.gzip)} gzip`);
for (const r of perRoute) console.log(r.status === 200 ? `${r.route.padEnd(36)} ${String(r.scripts).padStart(2)} scripts  ${kb(r.js_raw).padStart(10)} raw  ${kb(r.js_gzip).padStart(9)} gzip  html ${kb(r.html_bytes)}` : `${r.route.padEnd(36)} HTTP ${r.status}`);
