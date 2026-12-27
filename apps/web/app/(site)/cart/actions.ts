"use server";
import { revalidatePath } from "next/cache";
import { cartCall } from "@/lib/cart/server";
import type { Cart } from "@/lib/api/orders";

/* Cart Server Actions. The browser sends a configuration; Laravel validates and prices it. */

export type CartResult = { ok: true; cart: Cart } | { ok: false; message: string; issues?: string[] };

type AddInput =
  | { kind: "service"; plan_id: string; cycle: string; quantity?: number; domain?: string | null; currency?: string;
      config: { location?: string | null; options?: Record<string, string | number | boolean>; addons?: { slug: string; quantity: number }[]; compute?: { hostname: string; os_template_id: string; ssh_key_ids: string[] } } }
  | { kind: "domain_register" | "domain_renew"; domain: string; years: number; currency?: string }
  | { kind: "domain_transfer"; domain: string; years: number; currency?: string; config: { auth_code: string } };

function result(r: Awaited<ReturnType<typeof cartCall<Cart>>>): CartResult {
  if (r.ok) {
    revalidatePath("/cart");
    return { ok: true, cart: r.data };
  }
  const issues = r.problem.issues?.map((i) => (typeof i === "string" ? i : i.message));
  return { ok: false, message: r.problem.detail, issues };
}

export async function addToCartAction(input: AddInput): Promise<CartResult> {
  return result(await cartCall<Cart>("/items", "POST", input));
}

export async function updateCartAction(patch: { currency?: string; coupon_code?: string | null; country?: string | null }): Promise<CartResult> {
  return result(await cartCall<Cart>("", "PATCH", patch));
}

export async function updateCartItemAction(id: string, patch: { quantity?: number; cycle?: string; years?: number; domain?: string | null }): Promise<CartResult> {
  return result(await cartCall<Cart>(`/items/${encodeURIComponent(id)}`, "PATCH", patch));
}

export async function removeCartItemAction(id: string): Promise<CartResult> {
  return result(await cartCall<Cart>(`/items/${encodeURIComponent(id)}`, "DELETE"));
}
