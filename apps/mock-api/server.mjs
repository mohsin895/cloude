// NELSIS CLOUD — DEVELOPMENT-ONLY demo API.
// Implements docs/api/public-api.openapi.yaml with clearly labelled demo data so the website
// can be built and reviewed before the Laravel API exists. Every response carries meta.demo = true,
// which makes the site show a "Demo data" banner. Never point production at this server.
//
//   node apps/mock-api/server.mjs          (port 8787, or MOCK_API_PORT)
//
// Deliberately NOT faked: testimonials (empty until real, consented quotes exist in the CMS)
// and the SLA uptime target (null until Nelsis Limited approves the SLA).

import { createServer } from "node:http";
import { posts, kb, pages, faqs } from "./content.mjs";

const PORT = Number(process.env.MOCK_API_PORT || 8787);
const USD_RATE = 122; // demo conversion only

const ok = (res, data, status = 200) => {
  res.writeHead(status, { "Content-Type": "application/json", "Cache-Control": "no-store" });
  res.end(JSON.stringify({ data, meta: { demo: true, generated_at: new Date().toISOString() } }));
};
const fail = (res, status, message) => {
  res.writeHead(status, { "Content-Type": "application/json" });
  res.end(JSON.stringify({ message }));
};

const site = {
  name: "NELSIS CLOUD",
  legal_name: "Nelsis Limited",
  tagline: "Beyond Hosting. Complete Cloud Infrastructure.",
  support: { email: "support@example.com", phone: null, hours: "Support hours are set by Nelsis Limited (demo)" },
  address: null,
  sla: { uptime_target_percent: null, credit_policy: null },
  currencies: ["BDT", "USD"],
  default_currency: "BDT",
  features: { ai_assistant: "planned", live_chat: "planned", api_access: "planned" },
  social: [],
};

const cyclesFor = (kind) => (kind === "server" ? ["monthly", "quarterly", "annual"] : ["monthly", "annual", "biennial"]);
const discount = { monthly: 1, quarterly: 0.97, semiannual: 0.94, annual: 0.85, biennial: 0.78, triennial: 0.72, hourly: 1 };
const months = { monthly: 1, quarterly: 3, semiannual: 6, annual: 12, biennial: 24, triennial: 36 };

function prices(monthlyBdt, kind, setupBdt = 0) {
  const out = [];
  for (const cycle of cyclesFor(kind)) {
    const bdt = Math.round(monthlyBdt * months[cycle] * discount[cycle]) * 100;
    for (const currency of ["BDT", "USD"]) {
      const amt = currency === "BDT" ? bdt : Math.round((bdt / USD_RATE) / 100) * 100 - 1;
      out.push({ cycle, currency, amount_minor: amt, setup_fee_minor: currency === "BDT" ? setupBdt * 100 : Math.round((setupBdt / USD_RATE)) * 100, regular_amount_minor: null });
    }
  }
  return out;
}

const spec = (key, label, value, unit = null) => ({ key, label, value: String(value), unit });

function plan(category, kind, slug, name, monthly, specs, features, extra = {}) {
  return {
    id: `${category}-${slug}`,
    slug,
    name,
    tagline: extra.tagline ?? null,
    category_slug: category,
    featured: Boolean(extra.featured),
    specs,
    features,
    prices: monthly > 0 ? prices(monthly, kind, extra.setup ?? 0) : [], // 0 = quote only
    locations: extra.locations ?? ["sin", "fra", "nyc"],
    availability: extra.availability ?? "available",
    order_url: `https://portal.example.com/order/${category}/${slug}`,
  };
}

const hostingFeatures = ["Free SSL certificates", "Daily backups", "Email accounts", "One-click app installer"];
const categories = [
  { slug: "shared-hosting", name: "Shared Hosting", kind: "hosting", summary: "Affordable hosting for personal and small business sites.", plans: [
    plan("shared-hosting", "hosting", "starter", "Starter", 149, [spec("websites", "Websites", 1), spec("storage", "NVMe storage", 10, "GB"), spec("email", "Email accounts", 5), spec("bandwidth", "Bandwidth", "Unmetered")], hostingFeatures),
    plan("shared-hosting", "hosting", "plus", "Plus", 299, [spec("websites", "Websites", 5), spec("storage", "NVMe storage", 30, "GB"), spec("email", "Email accounts", 25), spec("bandwidth", "Bandwidth", "Unmetered")], [...hostingFeatures, "Free domain for the first year"], { featured: true, tagline: "Most chosen" }),
    plan("shared-hosting", "hosting", "pro", "Pro", 499, [spec("websites", "Websites", 25), spec("storage", "NVMe storage", 75, "GB"), spec("email", "Email accounts", 100), spec("bandwidth", "Bandwidth", "Unmetered")], [...hostingFeatures, "Free domain for the first year", "Staging"]),
  ]},
  { slug: "wordpress-hosting", name: "WordPress Hosting", kind: "hosting", summary: "Hosting tuned for WordPress and WooCommerce.", plans: [
    plan("wordpress-hosting", "hosting", "wp-starter", "WP Starter", 349, [spec("websites", "WordPress sites", 1), spec("storage", "NVMe storage", 20, "GB"), spec("php_workers", "PHP workers", 2), spec("visits", "Monthly visits guide", "25,000")], ["Staging site", "Server-level caching", "Automatic core updates", "Daily backups"]),
    plan("wordpress-hosting", "hosting", "wp-business", "WP Business", 699, [spec("websites", "WordPress sites", 5), spec("storage", "NVMe storage", 60, "GB"), spec("php_workers", "PHP workers", 4), spec("visits", "Monthly visits guide", "100,000")], ["Staging site", "Server-level caching", "Automatic core updates", "Daily backups", "Malware scanning"], { featured: true }),
    plan("wordpress-hosting", "hosting", "wp-store", "WP Store", 1290, [spec("websites", "WordPress sites", 10), spec("storage", "NVMe storage", 120, "GB"), spec("php_workers", "PHP workers", 8), spec("visits", "Monthly visits guide", "300,000")], ["WooCommerce-optimised", "Staging site", "Server-level caching", "Priority support"]),
  ]},
  { slug: "cloud-hosting", name: "Cloud Hosting", kind: "hosting", summary: "Hosting with guaranteed CPU and RAM per account.", plans: [
    plan("cloud-hosting", "hosting", "cloud-1", "Cloud 1", 990, [spec("cpu", "CPU cores", 2), spec("ram", "RAM", 3, "GB"), spec("storage", "NVMe storage", 100, "GB"), spec("websites", "Websites", 50)], ["Isolated resources", "Free SSL", "Daily backups", "Dedicated IP"]),
    plan("cloud-hosting", "hosting", "cloud-2", "Cloud 2", 1790, [spec("cpu", "CPU cores", 4), spec("ram", "RAM", 6, "GB"), spec("storage", "NVMe storage", 200, "GB"), spec("websites", "Websites", 100)], ["Isolated resources", "Free SSL", "Daily backups", "Dedicated IP"], { featured: true }),
    plan("cloud-hosting", "hosting", "cloud-3", "Cloud 3", 3290, [spec("cpu", "CPU cores", 6), spec("ram", "RAM", 12, "GB"), spec("storage", "NVMe storage", 300, "GB"), spec("websites", "Websites", 300)], ["Isolated resources", "Free SSL", "Daily backups", "Dedicated IP", "Priority support"]),
  ]},
  { slug: "reseller-hosting", name: "Reseller Hosting", kind: "hosting", summary: "White-label hosting for agencies.", plans: [
    plan("reseller-hosting", "hosting", "reseller-25", "Reseller 25", 1490, [spec("accounts", "Client accounts", 25), spec("storage", "NVMe storage", 100, "GB"), spec("bandwidth", "Bandwidth", 1, "TB")], ["White-label panel", "Free SSL for all domains", "Private nameservers"]),
    plan("reseller-hosting", "hosting", "reseller-75", "Reseller 75", 2990, [spec("accounts", "Client accounts", 75), spec("storage", "NVMe storage", 250, "GB"), spec("bandwidth", "Bandwidth", 3, "TB")], ["White-label panel", "Free SSL for all domains", "Private nameservers", "Daily backups"], { featured: true }),
  ]},
  { slug: "business-hosting", name: "Business Hosting", kind: "hosting", summary: "More resources and priority support.", plans: [
    plan("business-hosting", "hosting", "business", "Business", 1190, [spec("websites", "Websites", 50), spec("storage", "NVMe storage", 150, "GB"), spec("email", "Email accounts", "Unlimited"), spec("processes", "Entry processes", 60)], ["Priority support", "Off-site backups", "Malware protection", "Free migration"], { featured: true }),
    plan("business-hosting", "hosting", "business-pro", "Business Pro", 2190, [spec("websites", "Websites", 150), spec("storage", "NVMe storage", 300, "GB"), spec("email", "Email accounts", "Unlimited"), spec("processes", "Entry processes", 120)], ["Priority support", "Off-site backups", "Malware protection", "Free migration", "Dedicated IP"]),
  ]},
  { slug: "vps", name: "VPS Hosting", kind: "server", summary: "Virtual servers with full root access.", plans: [
    plan("vps", "server", "vps-1", "VPS 1", 790, [spec("cpu", "vCPU", 1), spec("ram", "RAM", 2, "GB"), spec("storage", "NVMe", 40, "GB"), spec("bandwidth", "Traffic", 2, "TB")], ["Root access", "Dedicated IPv4", "Snapshots"]),
    plan("vps", "server", "vps-2", "VPS 2", 1450, [spec("cpu", "vCPU", 2), spec("ram", "RAM", 4, "GB"), spec("storage", "NVMe", 80, "GB"), spec("bandwidth", "Traffic", 4, "TB")], ["Root access", "Dedicated IPv4", "Snapshots"], { featured: true, tagline: "Best for most apps" }),
    plan("vps", "server", "vps-4", "VPS 4", 2690, [spec("cpu", "vCPU", 4), spec("ram", "RAM", 8, "GB"), spec("storage", "NVMe", 160, "GB"), spec("bandwidth", "Traffic", 6, "TB")], ["Root access", "Dedicated IPv4", "Snapshots", "Weekly backups"]),
    plan("vps", "server", "vps-8", "VPS 8", 4990, [spec("cpu", "vCPU", 8), spec("ram", "RAM", 16, "GB"), spec("storage", "NVMe", 320, "GB"), spec("bandwidth", "Traffic", 8, "TB")], ["Root access", "Dedicated IPv4", "Snapshots", "Weekly backups"]),
  ]},
  { slug: "vds", name: "VDS Hosting", kind: "server", summary: "Dedicated CPU cores with virtual flexibility.", plans: [
    plan("vds", "server", "vds-4", "VDS 4", 4290, [spec("cpu", "Dedicated cores", 4), spec("ram", "RAM", 16, "GB"), spec("storage", "NVMe", 240, "GB"), spec("bandwidth", "Traffic", 10, "TB")], ["Pinned physical cores", "Guaranteed RAM", "Root access", "Snapshots"]),
    plan("vds", "server", "vds-8", "VDS 8", 7990, [spec("cpu", "Dedicated cores", 8), spec("ram", "RAM", 32, "GB"), spec("storage", "NVMe", 480, "GB"), spec("bandwidth", "Traffic", 20, "TB")], ["Pinned physical cores", "Guaranteed RAM", "Root access", "Snapshots"], { featured: true }),
    plan("vds", "server", "vds-16", "VDS 16", 14990, [spec("cpu", "Dedicated cores", 16), spec("ram", "RAM", 64, "GB"), spec("storage", "NVMe", 960, "GB"), spec("bandwidth", "Traffic", 32, "TB")], ["Pinned physical cores", "Guaranteed RAM", "Root access", "Snapshots", "Backups included"], { availability: "limited" }),
  ]},
  { slug: "dedicated", name: "Dedicated Servers", kind: "server", summary: "Single-tenant physical servers.", plans: [
    plan("dedicated", "server", "ds-e8", "DS E-8", 14500, [spec("cpu", "CPU", "8 cores / 16 threads"), spec("ram", "RAM", 64, "GB"), spec("storage", "Storage", "2 × 1 TB NVMe"), spec("port", "Port", 1, "Gbps")], ["IPMI access", "RAID 1", "5 IPv4 addresses"], { setup: 3000, locations: ["fra", "nyc"] }),
    plan("dedicated", "server", "ds-e16", "DS E-16", 24900, [spec("cpu", "CPU", "16 cores / 32 threads"), spec("ram", "RAM", 128, "GB"), spec("storage", "Storage", "2 × 2 TB NVMe"), spec("port", "Port", 1, "Gbps")], ["IPMI access", "RAID 1", "5 IPv4 addresses"], { featured: true, setup: 3000, locations: ["fra", "nyc", "sin"] }),
    plan("dedicated", "server", "ds-s24", "DS S-24 Storage", 29900, [spec("cpu", "CPU", "12 cores / 24 threads"), spec("ram", "RAM", 96, "GB"), spec("storage", "Storage", "8 × 8 TB HDD + 2 × 1 TB NVMe"), spec("port", "Port", 1, "Gbps")], ["IPMI access", "RAID 6", "Storage-optimised"], { setup: 5000, availability: "limited", locations: ["fra"] }),
  ]},
  { slug: "gpu", name: "GPU Servers", kind: "server", summary: "Accelerated compute for AI and rendering.", plans: [
    plan("gpu", "server", "gpu-1x", "GPU 1×", 39000, [spec("gpu", "GPU", "1 × data-center GPU, 24 GB"), spec("cpu", "CPU", 16, "vCPU"), spec("ram", "RAM", 64, "GB"), spec("storage", "NVMe", 1, "TB")], ["Dedicated GPU", "CUDA drivers on request", "Root access"], { locations: ["fra", "nyc"], availability: "limited" }),
    plan("gpu", "server", "gpu-2x", "GPU 2×", 74000, [spec("gpu", "GPU", "2 × data-center GPU, 48 GB each"), spec("cpu", "CPU", 32, "vCPU"), spec("ram", "RAM", 128, "GB"), spec("storage", "NVMe", 2, "TB")], ["Dedicated GPUs", "CUDA drivers on request", "Root access", "Private networking"], { featured: true, locations: ["fra"], availability: "limited" }),
    plan("gpu", "server", "gpu-8x", "GPU 8× cluster node", 0, [spec("gpu", "GPU", "8 × data-center GPU"), spec("cpu", "CPU", "Quoted"), spec("ram", "RAM", "Quoted"), spec("storage", "NVMe", "Quoted")], ["Quoted to your workload", "Multi-GPU interconnect where available"], { availability: "quote", locations: ["fra"] }),
  ]},
  { slug: "custom", name: "Custom Servers", kind: "server", summary: "Quoted builds to your specification.", plans: [] },
  { slug: "business-email", name: "Business Email", kind: "email", summary: "Email on your own domain.", plans: [
    plan("business-email", "hosting", "mail-basic", "Mail Basic", 99, [spec("storage", "Storage per mailbox", 10, "GB"), spec("aliases", "Aliases", 10)], ["Spam and virus filtering", "Webmail", "IMAP/SMTP"], { tagline: "Per mailbox" }),
    plan("business-email", "hosting", "mail-pro", "Mail Pro", 199, [spec("storage", "Storage per mailbox", 50, "GB"), spec("aliases", "Aliases", 50)], ["Spam and virus filtering", "Webmail", "IMAP/SMTP", "Calendar and contacts"], { featured: true, tagline: "Per mailbox" }),
  ]},
  { slug: "ssl", name: "SSL Certificates", kind: "addon", summary: "DV, OV, EV and wildcard certificates.", plans: [
    plan("ssl", "hosting", "dv", "Domain Validated", 150, [spec("validation", "Validation", "Domain"), spec("issuance", "Typical issuance", "Minutes")], ["One domain + www", "Installation help"]),
    plan("ssl", "hosting", "ov", "Organization Validated", 600, [spec("validation", "Validation", "Organisation"), spec("issuance", "Typical issuance", "1–3 business days")], ["Company name in certificate", "Installation help"], { featured: true }),
    plan("ssl", "hosting", "wildcard", "Wildcard DV", 900, [spec("validation", "Validation", "Domain"), spec("coverage", "Coverage", "*.yourdomain.com")], ["Unlimited first-level subdomains", "Installation help"]),
  ]},
  { slug: "cdn", name: "CDN Services", kind: "addon", summary: "Edge caching and delivery.", plans: [
    plan("cdn", "hosting", "cdn-start", "CDN Start", 390, [spec("bandwidth", "Included transfer", 500, "GB"), spec("zones", "Zones", 1)], ["Edge caching", "Free edge SSL", "Instant purge"]),
    plan("cdn", "hosting", "cdn-grow", "CDN Grow", 1190, [spec("bandwidth", "Included transfer", 2, "TB"), spec("zones", "Zones", 5)], ["Edge caching", "Free edge SSL", "Instant purge", "Analytics"], { featured: true }),
  ]},
  { slug: "backup", name: "Backup Services", kind: "addon", summary: "Off-site encrypted backups.", plans: [
    plan("backup", "hosting", "backup-100", "Backup 100", 290, [spec("storage", "Backup storage", 100, "GB"), spec("retention", "Retention", 30, "days")], ["Encrypted", "Self-service restore", "Failure alerts"]),
    plan("backup", "hosting", "backup-500", "Backup 500", 990, [spec("storage", "Backup storage", 500, "GB"), spec("retention", "Retention", 90, "days")], ["Encrypted", "Self-service restore", "Failure alerts", "Weekly restore test"], { featured: true }),
  ]},
  { slug: "managed-cloud", name: "Managed Cloud", kind: "service", summary: "Infrastructure managed by our engineers.", plans: [] },
];

const locations = [
  { code: "sin", city: "Singapore", country: "Singapore", country_code: "SG", region: "asia", lat: 1.35, lon: 103.82, products: ["vps", "vds", "dedicated", "cloud-hosting", "shared-hosting"], status: "live" },
  { code: "bom", city: "Mumbai", country: "India", country_code: "IN", region: "asia", lat: 19.08, lon: 72.88, products: ["vps", "cloud-hosting"], status: "live" },
  { code: "fra", city: "Frankfurt", country: "Germany", country_code: "DE", region: "europe", lat: 50.11, lon: 8.68, products: ["vps", "vds", "dedicated", "gpu", "cloud-hosting"], status: "live" },
  { code: "lon", city: "London", country: "United Kingdom", country_code: "GB", region: "europe", lat: 51.51, lon: -0.13, products: ["vps", "cloud-hosting"], status: "live" },
  { code: "nyc", city: "New York", country: "United States", country_code: "US", region: "north-america", lat: 40.71, lon: -74.01, products: ["vps", "vds", "dedicated", "gpu"], status: "live" },
  { code: "dac", city: "Dhaka", country: "Bangladesh", country_code: "BD", region: "asia", lat: 23.81, lon: 90.41, products: ["shared-hosting", "business-email"], status: "coming_soon" },
];

const tlds = [
  [".com", 1450, 1650, 1550], [".net", 1650, 1850, 1750], [".org", 1550, 1750, 1650], [".xyz", 250, 1650, 1500], [".io", 5200, 5900, 5500],
  [".co", 3200, 3600, 3400], [".info", 450, 2400, 2200], [".online", 350, 3800, 3500], [".store", 450, 5200, 4900], [".tech", 650, 5600, 5300],
].map(([tld, reg, ren, tr]) => ({
  tld, privacy_available: true, promo: reg < ren * 0.5, manual: false,
  prices: ["BDT", "USD"].map((c) => ({ currency: c, register_minor: c === "BDT" ? reg * 100 : Math.round(reg / USD_RATE * 100), renew_minor: c === "BDT" ? ren * 100 : Math.round(ren / USD_RATE * 100), transfer_minor: c === "BDT" ? tr * 100 : Math.round(tr / USD_RATE * 100) })),
}));
// .com.bd is registry-managed (BTCL) and processed manually: no online price.
tlds.push({ tld: ".com.bd", privacy_available: false, promo: false, manual: true, prices: [{ currency: "BDT", register_minor: null, renew_minor: null, transfer_minor: null }] });

function startingPrices(c) {
  const out = [];
  for (const currency of ["BDT", "USD"]) {
    const monthly = c.plans.flatMap((p) => p.prices.filter((x) => x.currency === currency && x.cycle === "monthly" && x.amount_minor > 0).map((x) => x.amount_minor));
    if (monthly.length) out.push({ amount_minor: Math.min(...monthly), currency, cycle: "monthly" });
  }
  return out;
}

const taken = new Set(["google", "facebook", "nelsis", "example", "amazon", "microsoft", "openai", "github"]);
function hash(s) { let h = 0; for (const c of s) h = (h * 31 + c.charCodeAt(0)) >>> 0; return h; }

function checkDomains(query) {
  const q = String(query || "").trim().toLowerCase().replace(/^https?:\/\//, "").replace(/\/.*$/, "");
  const m = /^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z.]{2,})?$/.exec(q);
  if (!m) return [{ domain: q || "(empty)", status: "invalid", premium: false, prices: [] }];
  const [, label, ext] = m;
  const exts = ext ? [ext, ...[".com", ".net", ".org", ".xyz", ".io", ".co"].filter((e) => e !== ext)] : [".com", ".net", ".org", ".xyz", ".io", ".co", ".online", ".store"];
  return exts.slice(0, 8).map((e) => {
    const t = tlds.find((x) => x.tld === e);
    const domain = label + e;
    if (!t || t.manual) return { domain, status: "unknown", premium: false, prices: [] };
    const isTaken = taken.has(label) || (label.length <= 3) || hash(domain) % 3 === 0;
    return { domain, status: isTaken ? "taken" : "available", premium: !isTaken && label.length <= 4, prices: isTaken ? [] : t.prices.map((p) => ({ currency: p.currency, register_minor: p.register_minor })) };
  });
}

function readJson(req) {
  return new Promise((resolve) => {
    let b = "";
    req.on("data", (c) => { b += c; if (b.length > 20000) req.destroy(); });
    req.on("end", () => { try { resolve(JSON.parse(b || "{}")); } catch { resolve(null); } });
  });
}

export default async function handler(req, res) {
  const url = new URL(req.url, "http://localhost");
  const p = url.pathname.replace(/^\/api\/v1\/public/, "");
  if (!url.pathname.startsWith("/api/v1/public")) return fail(res, 404, "Not found");
  await new Promise((r) => setTimeout(r, 40)); // a little realism

  if (req.method === "GET") {
    if (p === "/site") return ok(res, site);
    if (p === "/categories") return ok(res, categories.map(({ plans, ...c }) => ({ ...c, plan_count: plans.length, starting_prices: startingPrices({ plans }) })));
    let m;
    if ((m = /^\/categories\/([a-z0-9-]+)\/plans$/.exec(p))) {
      const c = categories.find((x) => x.slug === m[1]);
      if (!c) return fail(res, 404, "Unknown category");
      const { plans, ...cat } = c;
      return ok(res, { category: { ...cat, plan_count: plans.length, starting_prices: startingPrices(c) }, plans });
    }
    if (p === "/tlds") return ok(res, tlds);
    if (p === "/locations") return ok(res, locations);
    if (p === "/testimonials") return ok(res, []); // real quotes only; none yet
    if (p === "/faqs") return ok(res, faqs[url.searchParams.get("scope") || "home"] ?? faqs.general);
    if (p === "/posts") {
      const page = Number(url.searchParams.get("page") || 1);
      const list = posts.map(({ body_md, updated_at, ...s }) => s);
      return ok(res, { items: list.slice((page - 1) * 9, page * 9), page, pages: Math.max(1, Math.ceil(list.length / 9)), total: list.length });
    }
    if ((m = /^\/posts\/([a-z0-9-]+)$/.exec(p))) { const x = posts.find((y) => y.slug === m[1]); return x ? ok(res, x) : fail(res, 404, "Not found"); }
    if (p === "/kb/categories") return ok(res, kb.map((c) => ({ slug: c.slug, name: c.name, description: c.description, articles: c.articles.map(({ slug, title, summary }) => ({ slug, title, summary })) })));
    if ((m = /^\/kb\/articles\/([a-z0-9-]+)$/.exec(p))) {
      for (const c of kb) { const a = c.articles.find((y) => y.slug === m[1]); if (a) return ok(res, { ...a, category_slug: c.slug, category_name: c.name }); }
      return fail(res, 404, "Not found");
    }
    if ((m = /^\/pages\/([a-z0-9-]+)$/.exec(p))) { const x = pages[m[1]]; return x ? ok(res, x) : fail(res, 404, "Not found"); }
  }
  if (req.method === "POST") {
    const body = await readJson(req);
    if (!body) return fail(res, 422, "Invalid JSON");
    if (p === "/domains/check") return ok(res, { results: checkDomains(body.query) });
    if (p === "/domains/transfer-check") {
      const d = String(body.domain || "").trim().toLowerCase();
      if (!/^[a-z0-9-]+(\.[a-z]{2,})+$/.test(d)) return ok(res, { domain: d, eligible: false, reasons: ["Enter a full domain name such as example.com."], prices: [] });
      const t = tlds.find((x) => d.endsWith(x.tld));
      if (!t || t.manual) return ok(res, { domain: d, eligible: false, reasons: ["This extension cannot be transferred online. Contact support and we will handle it manually."], prices: [] });
      const recent = hash(d) % 5 === 0;
      return ok(res, recent
        ? { domain: d, eligible: false, reasons: ["The domain appears to have been registered or transferred in the last 60 days. Registry rules block transfers during this period."], prices: [] }
        : { domain: d, eligible: true, reasons: ["Unlock the domain at your current registrar.", "Get the authorization (EPP) code.", "Transfers add one year to the current expiry date."], prices: t.prices.map((x) => ({ currency: x.currency, transfer_minor: x.transfer_minor })) });
    }
    if (p === "/contact") {
      if (!body.name || !body.email || !body.message) return fail(res, 422, "Name, email and message are required.");
      return ok(res, { reference: "DEMO-" + Date.now().toString(36).toUpperCase() }, 202);
    }
  }
  fail(res, 404, "Not found");
}

// Vercel imports the handler; elsewhere this file starts its own server.
if (!process.env.VERCEL) createServer(handler).listen(PORT, () => console.log(`NELSIS demo API (DEVELOPMENT ONLY) on http://localhost:${PORT}/api/v1/public`));
