import type { Metadata } from "next";
import { getCart, signedIn } from "@/lib/cart/server";
import { Section } from "@/components/site/Section";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { CartView } from "@/components/site/CartView";

export const dynamic = "force-dynamic";
export const metadata: Metadata = { title: "Your cart", robots: { index: false } };

export default async function CartPage() {
  const data = await getCart();
  if (!data) return <Section><ApiUnavailable /></Section>;
  return <CartView initial={data.cart} countries={data.countries} signedIn={await signedIn()} />;
}
