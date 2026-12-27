import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { ServicesList } from "@/components/portal/ServicesList";

const TYPES: Record<string, { title: string; description: string }> = {
  hosting: { title: "Hosting management", description: "Shared, WordPress, cloud, reseller and business hosting accounts." },
  vps: { title: "VPS management", description: "Virtual private servers: power state, resources, IP addresses and usage." },
  vds: { title: "VDS management", description: "Virtual dedicated servers with reserved CPU cores." },
  gpu: { title: "GPU management", description: "GPU servers for training, inference and rendering." },
  dedicated: { title: "Dedicated servers", description: "Single-tenant bare-metal servers." },
};

export async function generateMetadata({ params }: { params: Promise<{ type: string }> }): Promise<Metadata> {
  return { title: TYPES[(await params).type]?.title ?? "Services" };
}

export default async function ServiceTypePage({ params, searchParams }: { params: Promise<{ type: string }>; searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const { type } = await params;
  const t = TYPES[type];
  if (!t) notFound();
  return <ServicesList base={`/account/services/${type}`} type={type} title={t.title} description={t.description} sp={await searchParams} />;
}
