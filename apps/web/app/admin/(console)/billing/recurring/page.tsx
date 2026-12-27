import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Recurring invoices" };
export const dynamic = "force-dynamic";

type T = { id: string; organization: string; name: string; currency: string; lines: { description: string; quantity: string; unit_amount: string }[]; interval: string; anchor_day: number; timezone: string; due_days: number; next_run_at: string; ends_at: string | null; active: boolean; invoices: number };

export default async function RecurringPage({ searchParams }: { searchParams: Promise<{ q?: string }> }) {
  const me = await requireStaff("billing.view");
  const manage = me.permissions.includes("billing.manage");
  const q = (await searchParams).q ?? "";
  const [res, orgs] = await Promise.all([
    backend<T[]>("/staff/billing/recurring", { auth: "staff" }),
    manage ? backend<{ id: string; name: string }[]>(`/staff/billing/organizations${q ? `?q=${encodeURIComponent(q)}` : ""}`, { auth: "staff" }) : null,
  ]);
  return (
    <>
      <PageHeader title="Recurring invoices" description="Fixed invoices raised on a day of the month at local midnight, e.g. retainers or managed services. Each run is raised once, even if the billing job repeats; a paused template never back-bills when resumed." />
      <FinanceNav active="/admin/billing/recurring" permissions={me.permissions} />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Table caption="Recurring templates" head={["Customer", "Template", "Schedule", "Next run", "Invoices", ""]} empty={res.data.length ? undefined : "No recurring invoices."}>
          {res.data.map((t) => (
            <tr key={t.id}>
              <td>{t.organization}</td>
              <td>{t.name}<span className="type-body-sm block text-ink-muted">{t.lines.map((l) => `${l.description} × ${l.quantity} @ ${t.currency} ${Number(l.unit_amount).toFixed(2)}`).join("; ")}</span></td>
              <td>{t.interval}, day {t.anchor_day}<span className="type-body-sm block text-ink-muted">{t.timezone} · due in {t.due_days} days</span></td>
              <td className="whitespace-nowrap">{t.active ? formatDateTime(t.next_run_at) : <Badge tone="neutral">Paused</Badge>}</td>
              <td className="tabular-nums">{t.invoices}</td>
              <td>{manage ? <ActionButton area="billing" path={`recurring/${t.id}`} method="PATCH" body={{ active: !t.active }} label={t.active ? "Pause" : "Resume"} /> : null}</td>
            </tr>
          ))}
        </Table>
      )}
      {manage ? (
        <Section title="New recurring invoice">
          <form action="/admin/billing/recurring" className="mb-4 flex flex-wrap items-end gap-2"><label className="type-body-sm flex flex-col gap-1">Find a customer<input name="q" defaultValue={q} className="h-10 w-64 rounded-md border border-line bg-surface px-3" /></label><button className="type-label h-10 rounded-md border border-line px-3">Search</button></form>
          <EntityForm area="billing" path="recurring" method="POST" submitLabel="Create" resetOnSave initial={{ currency: "BDT", interval: "monthly", anchor_day: 1, due_days: 14, timezone: "Asia/Dhaka", lines: [{ quantity: 1 }] }} fields={[
            { name: "organization_id", label: "Customer", type: "select", options: (orgs?.ok ? orgs.data : []).map((o) => ({ value: o.id, label: o.name })), required: true, width: "half" },
            { name: "name", label: "Name", type: "text", required: true, width: "half" },
            { name: "currency", label: "Currency", type: "select", options: [{ value: "BDT", label: "BDT" }, { value: "USD", label: "USD" }], width: "third" },
            { name: "interval", label: "Every", type: "select", options: [["monthly", "Month"], ["quarterly", "Quarter"], ["semiannual", "6 months"], ["annual", "Year"]].map(([v, l]) => ({ value: v!, label: l! })), width: "third" },
            { name: "anchor_day", label: "Day of month (1–28)", type: "number", required: true, width: "third" },
            { name: "timezone", label: "Timezone", type: "text", width: "third" },
            { name: "due_days", label: "Due in (days)", type: "number", width: "third" },
            { name: "starts_on", label: "First run on or after", type: "date", width: "third" },
            { name: "lines", label: "Lines", type: "rows", addLabel: "Add line", fields: [
              { name: "description", label: "Description", type: "text", required: true, width: "half" },
              { name: "quantity", label: "Qty", type: "number", required: true, width: "third" },
              { name: "unit_amount", label: "Unit price", type: "money", required: true, width: "third" }] }]} />
        </Section>
      ) : null}
    </>
  );
}
