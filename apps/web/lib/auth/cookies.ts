import "server-only";
import { cookies } from "next/headers";
import { randomBytes } from "node:crypto";

/* Backend-for-frontend session cookies.
   - The browser never sees an API token: it lives in an httpOnly, SameSite=Lax cookie that only this
     Next.js server reads; Laravel is called server-to-server.
   - Customer and staff sessions use different cookies; the staff cookie is scoped to /admin.
   - The device id is a random value that lets Laravel recognise this browser (new-device alerts,
     trusted devices). Laravel stores only an HMAC of it. */

const secure = process.env.NODE_ENV === "production" || process.env.NELSIS_SECURE_COOKIES === "true";

export const COOKIE = {
  customer: { name: "ncl_session", path: "/" },
  staff: { name: "ncl_admin", path: "/admin" },
  mfaCustomer: { name: "ncl_mfa", path: "/" },
  mfaStaff: { name: "ncl_admin_mfa", path: "/admin" },
  device: { name: "ncl_device", path: "/" },
} as const;

export type SessionKind = "customer" | "staff";

export async function readCookie(c: { name: string }): Promise<string | undefined> {
  return (await cookies()).get(c.name)?.value;
}

export async function setSessionCookie(kind: SessionKind, token: string, expiresAt: string | null, persistent: boolean): Promise<void> {
  const c = COOKIE[kind];
  (await cookies()).set(c.name, token, {
    httpOnly: true, secure, sameSite: "lax", path: c.path,
    // Without "remember me" the cookie ends with the browser session; the API token still has its own expiry.
    ...(persistent && expiresAt ? { expires: new Date(expiresAt) } : {}),
  });
}

export async function clearSessionCookie(kind: SessionKind): Promise<void> {
  const c = COOKIE[kind];
  (await cookies()).set(c.name, "", { httpOnly: true, secure, sameSite: "lax", path: c.path, maxAge: 0 });
}

export async function setChallenge(kind: SessionKind, challenge: string, remember = false): Promise<void> {
  const c = kind === "staff" ? COOKIE.mfaStaff : COOKIE.mfaCustomer;
  (await cookies()).set(c.name, JSON.stringify({ challenge, remember }), { httpOnly: true, secure, sameSite: "lax", path: c.path, maxAge: 300 });
}

export async function readChallenge(kind: SessionKind): Promise<{ challenge: string; remember: boolean } | null> {
  const raw = await readCookie(kind === "staff" ? COOKIE.mfaStaff : COOKIE.mfaCustomer);
  try { return raw ? JSON.parse(raw) : null; } catch { return null; }
}

export async function clearChallenge(kind: SessionKind): Promise<void> {
  const c = kind === "staff" ? COOKIE.mfaStaff : COOKIE.mfaCustomer;
  (await cookies()).set(c.name, "", { httpOnly: true, secure, sameSite: "lax", path: c.path, maxAge: 0 });
}

/** Returns the device id, creating the cookie if needed. Call only from Server Actions or Route Handlers. */
export async function ensureDeviceId(): Promise<string> {
  const jar = await cookies();
  const existing = jar.get(COOKIE.device.name)?.value;
  if (existing && /^[A-Za-z0-9_-]{32,128}$/.test(existing)) return existing;
  const id = randomBytes(32).toString("base64url");
  jar.set(COOKIE.device.name, id, { httpOnly: true, secure, sameSite: "lax", path: "/", maxAge: 60 * 60 * 24 * 400 });
  return id;
}
