import type { Metadata } from "next";
import { ServicesList } from "@/components/portal/ServicesList";

export const metadata: Metadata = { title: "SSL certificates" };

export default async function SslPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  return <ServicesList base="/account/ssl" type="ssl" title="SSL certificates" description="Certificates you have ordered. Validation and issuance are handled by our team with the certificate authority; status updates appear here." sp={await searchParams} />;
}
