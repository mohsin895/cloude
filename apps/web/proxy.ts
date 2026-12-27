import { NextResponse, type NextRequest } from "next/server";

/* Applies the redirect rules that staff maintain in the admin console (CMS > Redirects).
   Safety rules: the rules come from our own API only; a target must be a same-site path ("/…", never "//…" or a URL); a rule that
   points at itself is ignored; if the API is unreachable the last good rule set is kept and, with none, nothing is redirected
   (a page must never fail to load because the redirect list is down). Rules are cached in memory for 60 seconds. */

type Rule = { from: string; to: string; status: number };
const API = (process.env.NELSIS_API_URL ?? "").replace(/\/+$/, "");
const TTL_MS = 60_000;
const STATUS = new Set([301, 302, 307, 308]);
let cached: { at: number; rules: Map<string, Rule> } | null = null;
let inflight: Promise<void> | null = null;

const normalise = (p: string) => (p.length > 1 ? p.replace(/\/+$/, "") : p).toLowerCase();
const safeTarget = (t: string) => t.startsWith("/") && !t.startsWith("//") && !t.includes("\\");

async function refresh(): Promise<void> {
  try {
    const res = await fetch(`${API}/api/v1/public/redirects`, { signal: AbortSignal.timeout(1500), headers: { accept: "application/json" }, cache: "no-store" });
    if (!res.ok) throw new Error(String(res.status));
    const body = (await res.json()) as { data?: Rule[] };
    const rules = new Map<string, Rule>();
    for (const r of body.data ?? []) {
      if (typeof r.from === "string" && typeof r.to === "string" && STATUS.has(r.status) && safeTarget(r.to) && safeTarget(r.from)) rules.set(normalise(r.from), r);
    }
    cached = { at: Date.now(), rules };
  } catch {
    // keep serving the previous rules; retry after a short delay rather than on every request
    cached = { at: Date.now() - TTL_MS + 10_000, rules: cached?.rules ?? new Map() };
  }
}

export async function proxy(req: NextRequest) {
  if (API && (!cached || Date.now() - cached.at > TTL_MS)) {
    inflight ??= refresh().finally(() => { inflight = null; });
    if (!cached) await inflight; // first request only; later refreshes happen in the background
  }
  const rule = cached?.rules.get(normalise(req.nextUrl.pathname));
  if (rule && normalise(rule.to) !== normalise(req.nextUrl.pathname)) {
    const target = new URL(rule.to, req.nextUrl.origin);
    if (!rule.to.includes("?")) target.search = req.nextUrl.search;
    return NextResponse.redirect(target, rule.status);
  }
  return NextResponse.next();
}

export const config = {
  matcher: ["/((?!_next/|api/|admin|account|auth|login|register|favicon|icon\\.|robots\\.txt|sitemap\\.xml|opengraph-image).*)"],
};
