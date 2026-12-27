import "server-only";
import { cookies } from "next/headers";
import { backend, type BackendResult } from "@/lib/auth/backend";
import { COOKIE } from "@/lib/auth/cookies";
import { ORG_COOKIE } from "@/lib/portal/org";
import type { Cart, Country } from "@/lib/api/orders";

/* Cart access for the website. A guest cart is identified by a random token kept in an httpOnly
   cookie (the browser never reads it); a signed-in customer uses their account cart. Prices always
   come from Laravel, which re-prices every item on every read. */

export const CART_COOKIE = "ncl_cart";
const secure = process.env.NODE_ENV === "production" || process.env.NELSIS_SECURE_COOKIES === "true";

export async function cartHeaders(): Promise<Record<string, string>> {
  const jar = await cookies();
  const token = jar.get(CART_COOKIE)?.value;
  let org = jar.get(ORG_COOKIE)?.value;
  // A signed-in customer who never switched organisations has no cookie. The portal then uses their first organisation, so the
  // cart must too: renewals are only accepted for domains in the organisation named here (the API re-checks membership).
  if (!org && jar.get(COOKIE.customer.name)?.value) {
    const list = await backend<{ id: string }[]>("/organizations", { auth: "customer" });
    if (list.ok && list.data.length > 0) org = list.data[0].id;
  }
  return { ...(token ? { "X-Cart-Token": token } : {}), ...(org ? { "X-Organization-Id": org } : {}) };
}

export async function signedIn(): Promise<boolean> {
  return Boolean((await cookies()).get(COOKIE.customer.name)?.value);
}

export async function cartCall<T = Cart>(path: string, method: "GET" | "POST" | "PATCH" | "DELETE" = "GET", body?: unknown): Promise<BackendResult<T>> {
  const r = await backend<T>(`/cart${path}`, { method, body, auth: (await signedIn()) ? "customer" : null, headers: await cartHeaders() });
  const token = r.ok ? (r.meta.cart_token as string | undefined) : undefined;
  if (token) {
    (await cookies()).set(CART_COOKIE, token, { httpOnly: true, secure, sameSite: "lax", path: "/", maxAge: 60 * 60 * 24 * 30 });
  }
  return r;
}

export async function getCart(): Promise<{ cart: Cart; countries: Country[] } | null> {
  const r = await cartCall<Cart>("");
  return r.ok ? { cart: r.data, countries: (r.meta.countries as Country[] | undefined) ?? [] } : null;
}

/** After sign-in: move the guest cart into the account cart, then forget the guest token. */
export async function claimGuestCart(token: string): Promise<void> {
  const jar = await cookies();
  const guest = jar.get(CART_COOKIE)?.value;
  if (!guest) return;
  await backend("/cart/claim", { method: "POST", auth: { token }, headers: { "X-Cart-Token": guest } });
  jar.set(CART_COOKIE, "", { httpOnly: true, secure, sameSite: "lax", path: "/", maxAge: 0 });
}
