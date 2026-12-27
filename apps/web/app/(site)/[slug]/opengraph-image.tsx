import { ogImage, ogSize } from "@/lib/og";
import { productBySlug, products } from "@/lib/content/products";

export const size = ogSize;
export const contentType = "image/png";
export const alt = "NELSIS CLOUD product";

export function generateStaticParams() {
  return products.map((p) => ({ slug: p.slug }));
}

export default async function Image({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params;
  const p = productBySlug[slug];
  return ogImage({ eyebrow: p?.eyebrow ?? "NELSIS CLOUD", title: p?.title ?? "Complete cloud infrastructure" });
}
