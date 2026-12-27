#!/usr/bin/env node
/* Technical SEO audit of a running site. Usage: node seo-audit.mjs <baseUrl> <out.json>
   Crawls every URL in /sitemap.xml and checks: HTTP 200, one <title> (10-70 chars), meta description (50-170), exactly one <h1>, self-referencing canonical,
   robots meta not noindex, valid JSON-LD, <html lang>, Open Graph title/image. Then follows internal links on those pages and flags broken ones (4xx/5xx),
   and lists sitemap URLs that no other crawled page links to (orphans). Also checks robots.txt and that the sitemap does not list noindex or disallowed URLs.
   It reads what the server sends; it does not execute JavaScript and does not say anything about rankings. */
import { writeFileSync } from "node:fs";
const base = process.argv[2].replace(/\/$/, "");
const out = process.argv[3];
const get = async (u) => { try { const r = await fetch(u, { redirect: "manual", headers: { "User-Agent": "nelsis-seo-audit" } }); return { status: r.status, text: r.status === 200 ? await r.text() : "", loc: r.headers.get("location") }; } catch (e) { return { status: 0, text: "", error: String(e) }; } };
const sm = await get(base + "/sitemap.xml");
const urls = [...sm.text.matchAll(/<loc>([^<]+)<\/loc>/g)].map((m) => m[1]);
const norm = (u) => { const x = new URL(u, base); return x.origin === new URL(base).origin ? x.pathname.replace(/\/$/, "") || "/" : null; };
const robotsTxt = (await get(base + "/robots.txt")).text;
const disallow = [...robotsTxt.matchAll(/^Disallow:\s*(\S+)/gim)].map((m) => m[1]);
const pages = [], inbound = new Map(), allLinks = new Set();
for (const u of urls) {
  const path = norm(u) ?? u;
  const r = await get(new URL(path, base).href);
  const p = { url: path, status: r.status, problems: [] };
  if (r.status !== 200) { p.problems.push(`HTTP ${r.status}`); pages.push(p); continue; }
  const h = r.text;
  const title = /<title[^>]*>([^<]*)<\/title>/i.exec(h)?.[1]?.trim() ?? "";
  const desc = /<meta name="description" content="([^"]*)"/i.exec(h)?.[1] ?? "";
  const h1 = (h.match(/<h1[\s>]/gi) ?? []).length;
  const canon = /<link rel="canonical" href="([^"]*)"/i.exec(h)?.[1];
  const robots = /<meta name="robots" content="([^"]*)"/i.exec(h)?.[1] ?? "";
  if (title.length < 10 || title.length > 70) p.problems.push(`title length ${title.length}`);
  if (desc.length < 50 || desc.length > 170) p.problems.push(`description length ${desc.length}`);
  if (h1 !== 1) p.problems.push(`h1 count ${h1}`);
  if (!canon) p.problems.push("no canonical"); else if ((norm(canon) ?? canon) !== path) p.problems.push(`canonical is ${canon}`);
  if (/noindex/i.test(robots)) p.problems.push("noindex page listed in sitemap");
  if (disallow.some((d) => d !== "/" && path.startsWith(d.replace(/\/$/, "")) && d.length > 1)) p.problems.push("sitemap URL is disallowed in robots.txt");
  if (!/<html[^>]*\slang="[a-z-]+"/i.test(h)) p.problems.push("no html lang");
  if (!/property="og:title"/i.test(h) || !/property="og:image"/i.test(h)) p.problems.push("missing og:title/og:image");
  let ld = 0;
  for (const m of h.matchAll(/<script type="application\/ld\+json"[^>]*>([\s\S]*?)<\/script>/gi)) { try { JSON.parse(m[1]); ld++; } catch { p.problems.push("invalid JSON-LD"); } }
  if (ld === 0) p.problems.push("no structured data");
  Object.assign(p, { title_len: title.length, description_len: desc.length, jsonld_blocks: ld });
  for (const m of h.matchAll(/<a [^>]*href="([^"#]+)"/gi)) { const t = norm(m[1]); if (t && !t.startsWith("/_next")) { allLinks.add(t); if (t !== path) inbound.set(t, (inbound.get(t) ?? 0) + 1); } }
  pages.push(p);
}
const sitemapPaths = new Set(urls.map((u) => norm(u)));
const orphans = [...sitemapPaths].filter((p) => p && p !== "/" && !inbound.has(p));
const broken = [];
for (const l of allLinks) { if (sitemapPaths.has(l)) continue; const r = await get(new URL(l, base).href); if (r.status >= 400 || r.status === 0) broken.push({ link: l, status: r.status }); }
const summary = { generated_at: new Date().toISOString(), base, sitemap_urls: urls.length, pages_ok: pages.filter((p) => p.problems.length === 0).length, pages_with_problems: pages.filter((p) => p.problems.length).length, orphans, broken_internal_links: broken, robots_txt_has_sitemap: /Sitemap:/i.test(robotsTxt) };
writeFileSync(out, JSON.stringify({ ...summary, pages }, null, 2) + "\n");
console.log(JSON.stringify(summary, null, 1));
for (const p of pages.filter((p) => p.problems.length)) console.log(p.url, "->", p.problems.join("; "));
