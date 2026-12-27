import type { Metadata } from "next";
import { ServicesList } from "@/components/portal/ServicesList";

export const metadata: Metadata = { title: "My services" };

export default async function ServicesPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  return <ServicesList base="/account/services" title="My services" description="Every service in this organisation. Filter by type or status, or search by name, hostname or IP address." sp={await searchParams} />;
}
