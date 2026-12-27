import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { getStatusIncident } from "@/lib/api/endpoints";
import { IncidentCard } from "../../StatusBits";

export const revalidate = 30;
export const metadata: Metadata = { title: "Incident · NELSIS CLOUD status" };

export default async function IncidentPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  if (!/^[0-9a-z]{26}$/.test(id)) notFound();
  const r = await getStatusIncident(id);
  if (!r.ok) { if (r.status === 404) notFound(); throw new Error("Status temporarily unavailable"); }
  return (
    <div className="mx-auto max-w-[800px] px-4 pb-20 pt-10">
      <p className="type-body-sm mb-4"><Link href="/status" className="text-primary underline underline-offset-4">← All services</Link></p>
      <IncidentCard i={r.data} />
    </div>
  );
}
