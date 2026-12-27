import "server-only";
import { cookies, headers } from "next/headers";
import { COOKIE, type SessionKind } from "./cookies";
import type { Problem } from "./types";

/* Server-to-server client for Laravel's authenticated APIs.
   Every request carries the site key, so Laravel adopts the visitor's real IP and user agent
   (X-Client-IP / X-Client-User-Agent) for rate limits, lockouts, login history and device labels. */

export type BackendResult<T> =
  | { ok: true; status: number; data: T; meta: Record<string, unknown> }
  | { ok: false; status: number; problem: Problem };

type Options = {
  method?: "GET" | "POST" | "PUT" | "PATCH" | "DELETE";
  body?: unknown;
  /** Which session cookie authenticates the call; or an explicit token; or none. */
  auth?: SessionKind | { token: string } | null;
  deviceId?: string;
  /** Extra headers (cart token, organisation, Idempotency-Key). */
  headers?: Record<string, string>;
};

function base(): string | null {
  const url = process.env.NELSIS_API_URL;
  return url ? url.replace(/\/+$/, "") + "/api/v1" : null;
}

async function requestHeaders(opts: Options): Promise<Record<string, string>> {
  const h = await headers();
  const jar = await cookies();
  const token = opts.auth == null ? undefined : typeof opts.auth === "object" ? opts.auth.token : jar.get(COOKIE[opts.auth].name)?.value;
  const ip = h.get("x-forwarded-for")?.split(",")[0]?.trim() || h.get("x-real-ip") || undefined;
  const deviceId = opts.deviceId ?? jar.get(COOKIE.device.name)?.value;

  const reqHeaders: Record<string, string> = {
    Accept: "application/json",
    "X-Request-Id": crypto.randomUUID(),
    ...(process.env.NELSIS_API_SITE_KEY ? { "X-Site-Key": process.env.NELSIS_API_SITE_KEY } : {}),
    ...(ip ? { "X-Client-IP": ip } : {}),
    ...(h.get("user-agent") ? { "X-Client-User-Agent": h.get("user-agent")! } : {}),
    ...(deviceId ? { "X-Device-Id": deviceId } : {}),
    ...(token ? { Authorization: `Bearer ${token}` } : {}),
    ...(opts.body !== undefined ? { "Content-Type": "application/json" } : {}),
    ...(opts.headers ?? {}),
  };
  return reqHeaders;
}

/** The raw response (for streamed downloads such as CSV exports). Null when the API is not configured or unreachable. */
export async function backendRaw(path: string, opts: Options = {}): Promise<Response | null> {
  const root = base();
  if (!root) return null;
  try {
    return await fetch(root + path, { method: "GET", headers: await requestHeaders(opts), cache: "no-store", signal: AbortSignal.timeout(60_000) });
  } catch {
    return null;
  }
}

export async function backend<T>(path: string, opts: Options = {}): Promise<BackendResult<T>> {
  const root = base();
  if (!root) return { ok: false, status: 0, problem: { status: 0, code: "config", detail: "The account service is not configured." } };
  const reqHeaders = await requestHeaders(opts);

  try {
    const res = await fetch(root + path, {
      method: opts.method ?? (opts.body !== undefined ? "POST" : "GET"),
      headers: reqHeaders,
      body: opts.body !== undefined ? JSON.stringify(opts.body) : undefined,
      cache: "no-store",
      signal: AbortSignal.timeout(10_000),
    });
    if (res.status === 204) return { ok: true, status: 204, data: null as T, meta: {} };
    const json = await res.json().catch(() => null);
    if (!res.ok) {
      const p = (json ?? {}) as Partial<Problem>;
      return { ok: false, status: res.status, problem: { status: res.status, code: p.code ?? `http.${res.status}`, detail: p.detail ?? "Something went wrong. Please try again.", errors: p.errors, retry_after_seconds: p.retry_after_seconds, issues: p.issues, totals: p.totals } };
    }
    return { ok: true, status: res.status, data: json?.data as T, meta: json?.meta ?? {} };
  } catch {
    return { ok: false, status: 0, problem: { status: 0, code: "network", detail: "The account service is temporarily unavailable. Please try again shortly." } };
  }
}

/** A multipart upload (ticket attachments). The browser never talks to Laravel: the file passes through the Server Action. */
export async function backendForm<T>(path: string, form: FormData, opts: Omit<Options, "body" | "method"> = {}): Promise<BackendResult<T>> {
  const root = base();
  if (!root) return { ok: false, status: 0, problem: { status: 0, code: "config", detail: "The account service is not configured." } };
  const reqHeaders = await requestHeaders({ ...opts });
  try {
    const res = await fetch(root + path, { method: "POST", headers: reqHeaders, body: form, cache: "no-store", signal: AbortSignal.timeout(60_000) });
    const json = await res.json().catch(() => null);
    if (!res.ok) {
      const p = (json ?? {}) as Partial<Problem>;
      return { ok: false, status: res.status, problem: { status: res.status, code: p.code ?? `http.${res.status}`, detail: p.detail ?? "Something went wrong. Please try again.", errors: p.errors, retry_after_seconds: p.retry_after_seconds, issues: p.issues, totals: p.totals } };
    }
    return { ok: true, status: res.status, data: json?.data as T, meta: json?.meta ?? {} };
  } catch {
    return { ok: false, status: 0, problem: { status: 0, code: "network", detail: "The account service is temporarily unavailable. Please try again shortly." } };
  }
}
