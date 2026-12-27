import type { Metadata } from "next";
import { ServicesList } from "@/components/portal/ServicesList";

export const metadata: Metadata = { title: "Backups" };

export default async function BackupsPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  return <ServicesList base="/account/backups" type="backup" title="Backups" description="Off-site backup storage. Restores are requested through support, so a person checks each restore before it overwrites data." sp={await searchParams} />;
}
