import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ExportPicker } from "@/components/admin/FinanceForms";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Accounting exports" };
export const dynamic = "force-dynamic";

export default async function ExportsPage() {
  const me = await requireStaff("billing.export");
  return (
    <>
      <PageHeader title="Accounting exports" description="CSV files for your accountant or accounting software. Dates follow the billing timezone; amounts are decimals with their currency, with separate debit and credit columns. Each export is recorded in the activity log." />
      <FinanceNav active="/admin/billing/exports" permissions={me.permissions} />
      <Section title="Download"><ExportPicker /></Section>
      <Section title="What each file holds">
        <ul className="type-body-md flex list-disc flex-col gap-1 pl-5 text-ink">
          <li><strong>General journal</strong> — every posted ledger line: date, transaction, account, debit, credit, currency, reference, and the entry it reverses.</li>
          <li><strong>Trial balance</strong> — each account’s total debits, credits and balance at the end date, per currency.</li>
          <li><strong>Invoices / credit notes</strong> — documents issued in the range with subtotal, tax and total.</li>
          <li><strong>Payments</strong> — verified payments received, with gateway and reference.</li>
          <li><strong>Tax</strong> — tax charged and credited per tax name and rate.</li>
        </ul>
      </Section>
    </>
  );
}
