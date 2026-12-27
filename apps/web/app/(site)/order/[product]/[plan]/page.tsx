import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { apiGet } from "@/lib/api/client";
import type { ProductDetail } from "@/lib/api/catalog";
import { pageMetadata } from "@/lib/seo";
import { Section } from "@/components/site/Section";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { ConfigWizard } from "@/components/site/ConfigWizard";

export const revalidate = 60;

type Params = { product: string; plan: string };

export async function generateMetadata({ params }: { params: Promise<Params> }): Promise<Metadata> {
  const { product, plan } = await params;
  const res = await apiGet<ProductDetail>(`/products/${product}`, { tags: ["catalog", `catalog:${product}`], revalidate: 60 });
  const p = res.ok ? res.data.plans.find((x) => x.slug === plan) : undefined;
  return { ...pageMetadata({ title: p && res.ok ? `Configure ${res.data.product.name} ${p.name}` : "Configure your plan", description: "Choose a location, billing period and options and see the full price before you order.", path: `/order/${product}/${plan}` }), robots: { index: false } };
}

export default async function OrderPage({ params, searchParams }: { params: Promise<Params>; searchParams: Promise<Record<string, string | undefined>> }) {
  const { product, plan } = await params;
  const res = await apiGet<ProductDetail>(`/products/${product}`, { tags: ["catalog", `catalog:${product}`], revalidate: 60 });
  if (!res.ok) {
    if (res.status === 404) notFound();
    return <Section><ApiUnavailable /></Section>;
  }
  if (!res.data.plans.some((p) => p.slug === plan)) notFound();
  return <ConfigWizard detail={res.data} initialPlan={plan} initial={await searchParams} />;
}
