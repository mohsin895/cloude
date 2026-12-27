import "server-only";
import type { Envelope } from "./types";

/* Server-side client for the Laravel public API.
   - The base URL is server-only (NELSIS_API_URL); the browser never talks to Laravel directly.
   - GETs are cached with ISR: revalidated every `revalidate` seconds and on demand by tag
     (Laravel calls /api/revalidate when catalog or CMS content changes).
   - Failures never throw into pages: callers get { ok: false } and render an honest
     "temporarily unavailable" state instead of invented prices. */

export type ApiResult<T> = { ok: true; data: T; demo: boolean } | { ok: false; status: number; error: string };

const DEFAULT_REVALIDATE = 300;

export function apiBase(): string | null {
  const url = process.env.NELSIS_API_URL;
  return url ? url.replace(/\/+$/, "") : null;
}

export async function apiGet<T>(path: string, opts: { tags?: string[]; revalidate?: number; query?: Record<string, string | number | undefined> } = {}): Promise<ApiResult<T>> {
  const r = await apiGetWithMeta<T>(path, opts);
  return r.ok ? { ok: true, data: r.data, demo: r.demo } : r;
}

/** Like apiGet, but also returns the envelope's meta (facets, totals). */
export async function apiGetWithMeta<T, M = Record<string, unknown>>(path: string, opts: { tags?: string[]; revalidate?: number; query?: Record<string, string | number | undefined> } = {}): Promise<(ApiResult<T> & { ok: false }) | { ok: true; data: T; demo: boolean; meta: M }> {
  const base = apiBase();
  if (!base) return { ok: false, status: 0, error: "NELSIS_API_URL is not configured" };
  const qs = opts.query
    ? "?" + new URLSearchParams(Object.entries(opts.query).filter(([, v]) => v !== undefined).map(([k, v]) => [k, String(v)])).toString()
    : "";
  try {
    const res = await fetch(`${base}/api/v1/public${path}${qs}`, {
      headers: { Accept: "application/json" },
      next: { revalidate: opts.revalidate ?? DEFAULT_REVALIDATE, tags: ["api", ...(opts.tags ?? [])] },
      signal: AbortSignal.timeout(6000),
    });
    if (!res.ok) return { ok: false, status: res.status, error: `API responded ${res.status}` };
    const body = (await res.json()) as Envelope<T>;
    return { ok: true, data: body.data, demo: Boolean(body.meta?.demo), meta: (body.meta ?? {}) as unknown as M };
  } catch (e) {
    return { ok: false, status: 0, error: e instanceof Error ? e.message : "Network error" };
  }
}

export async function apiPost<T>(path: string, payload: unknown, opts: { clientIp?: string } = {}): Promise<ApiResult<T>> {
  const base = apiBase();
  if (!base) return { ok: false, status: 0, error: "NELSIS_API_URL is not configured" };
  try {
    const res = await fetch(`${base}/api/v1/public${path}`, {
      method: "POST",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        ...(opts.clientIp ? { "X-Forwarded-For": opts.clientIp } : {}),
        ...(process.env.NELSIS_API_SITE_KEY ? { "X-Site-Key": process.env.NELSIS_API_SITE_KEY } : {}),
      },
      body: JSON.stringify(payload),
      cache: "no-store",
      signal: AbortSignal.timeout(8000),
    });
    if (!res.ok) {
      let error = `API responded ${res.status}`;
      try {
        const b = (await res.json()) as { message?: string };
        if (b.message) error = b.message;
      } catch { /* not JSON */ }
      return { ok: false, status: res.status, error };
    }
    const body = (await res.json()) as Envelope<T>;
    return { ok: true, data: body.data, demo: Boolean(body.meta?.demo) };
  } catch (e) {
    return { ok: false, status: 0, error: e instanceof Error ? e.message : "Network error" };
  }
}
