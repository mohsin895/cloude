import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { Back, Denied } from "@/components/portal/Bits";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { Department, ServiceRow } from "@/lib/portal/types";
import { NewTicketForm } from "./NewTicketForm";

export const metadata: Metadata = { title: "New ticket" };

export default async function NewTicketPage({ searchParams }: { searchParams: Promise<{ service?: string }> }) {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("support.manage")) return <Denied what="opening tickets" />;
  const [depts, services] = await Promise.all([
    portal<Department[]>(active.org.id, "support/departments"),
    active.can("services.view") ? portal<ServiceRow[]>(active.org.id, "services", { query: { per_page: 100, sort: "name" } }) : null,
  ]);
  return (
    <>
      <Back href="/account/support" label="Support" />
      <PageHeader title="New support ticket" description="Our team replies here and by email. Everyone in your organisation with support access can follow the ticket." />
      {active.can("ai.use") ? <p className="type-body-sm mb-4 text-ink-muted">Not sure how to describe it? <Link href="/account/assistant" className="text-primary underline">Ask the AI assistant</Link>; it can draft the ticket for you to review.</p> : null}
      <NewTicketForm departments={depts.ok ? depts.data : []} services={services?.ok ? services.data.map((s) => ({ id: s.id, name: s.name })) : []} service={(await searchParams).service} />
    </>
  );
}
