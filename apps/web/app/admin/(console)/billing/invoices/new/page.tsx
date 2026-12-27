import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { InvoiceCreator } from "@/components/admin/FinanceForms";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Back } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "New invoice" };
export const dynamic = "force-dynamic";

export default async function NewInvoice({ searchParams }: { searchParams: Promise<{ organization?: string; q?: string }> }) {
  const me = await requireStaff("billing.manage");
  const sp = await searchParams;
  const orgs = await backend<{ id: string; name: string; owner_email: string | null }[]>(`/staff/billing/organizations${sp.q ? `?q=${encodeURIComponent(sp.q)}` : ""}`, { auth: "staff" });
  const currencies = await backend<{ code: string; enabled: boolean }[]>("/staff/billing/currencies", { auth: "staff" });
  return (
    <>
      <Back href="/admin/billing/invoices" label="Invoices" />
      <PageHeader title="New one-time invoice" description="Tax is worked out per line from the customer’s country and the tax class. The invoice is numbered and emailed when issued; save as a draft to review first." />
      <FinanceNav active="/admin/billing/invoices" permissions={me.permissions} />
      <Section title="Invoice">
        <InvoiceCreator organizations={orgs.ok ? orgs.data.map((o) => ({ id: o.id, name: o.name })) : []} preselected={sp.organization} search={sp.q ?? ""}
          currencies={currencies.ok ? currencies.data.filter((c) => c.enabled).map((c) => c.code) : ["BDT"]} />
      </Section>
    </>
  );
}
