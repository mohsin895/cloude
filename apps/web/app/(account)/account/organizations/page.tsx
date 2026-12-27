import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { backend } from "@/lib/auth/backend";
import { ROLE_LABEL } from "@/lib/auth/format";
import { requireCustomer } from "@/lib/auth/session";
import type { OrgSummary } from "@/lib/auth/types";
import { CreateOrganization } from "./CreateOrganization";

export const metadata: Metadata = { title: "Organisations" };

export default async function OrganizationsPage({ searchParams }: { searchParams: Promise<{ left?: string }> }) {
  await requireCustomer("/account/organizations");
  const { left } = await searchParams;
  const r = await backend<OrgSummary[]>("/organizations", { auth: "customer" });
  return (
    <>
      <PageHeader title="Organisations" description="Services, invoices and team access belong to an organisation. You can belong to several." />
      {left ? <Notice tone="info" className="mb-6">You left the organisation.</Notice> : null}
      <Section title="Your organisations">
        <ul className="divide-y divide-line" data-testid="organizations">
          {(r.ok ? r.data : []).map((o) => (
            <li key={o.id}>
              <Link href={`/account/organizations/${o.id}`} className="flex items-center justify-between gap-3 py-3 hover:text-primary">
                <span className="type-label text-ink">{o.name}</span>
                <span className="flex items-center gap-2"><Badge tone={o.role === "owner" ? "primary" : "neutral"}>{ROLE_LABEL[o.role]}</Badge><span aria-hidden="true">→</span></span>
              </Link>
            </li>
          ))}
        </ul>
      </Section>
      <Section title="Create an organisation" description="For a separate business or client. You will be its owner.">
        <CreateOrganization />
      </Section>
    </>
  );
}
