import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Billing policy" };
export const dynamic = "force-dynamic";

type Policy = Record<string, number | number[] | string>;
type Rate = { id: string; base: string; quote: string; rate: string; source: string; effective_at: string; note: string | null };
type Currency = { code: string; name: string; symbol: string | null; minor_unit: number; enabled: boolean; in_use: boolean; default: boolean };

export default async function BillingSettings() {
  const me = await requireStaff("billing.view");
  const can = (p: string) => me.permissions.includes(p);
  const [policy, rates, currencies] = await Promise.all([
    backend<Policy>("/staff/billing/policy", { auth: "staff" }),
    backend<Rate[]>("/staff/billing/exchange-rates", { auth: "staff" }),
    backend<Currency[]>("/staff/billing/currencies", { auth: "staff" }),
  ]);
  const codes = currencies.ok ? currencies.data.map((c) => ({ value: c.code, label: c.code })) : [];
  return (
    <>
      <PageHeader title="Policy, rates & currencies" description="Settings the billing run uses. Changes apply from the next run and are recorded in the activity log." />
      <FinanceNav active="/admin/billing/settings" permissions={me.permissions} />
      {policy.ok ? (
        <Section title="Renewals and late payment" description={`Dates are worked out in ${String(policy.data.timezone)}. Reporting currency: ${String(policy.data.reporting_currency)}.`}>
          {can("billing.manage") ? (
            <EntityForm area="billing" path="policy" method="PUT" initial={{ ...policy.data, reminder_days_before: (policy.data.reminder_days_before as number[]).join(", "), reminder_days_after: (policy.data.reminder_days_after as number[]).join(", ") }} fields={[
              { name: "renewal_lead_days", label: "Invoice renewals this many days early", type: "number", required: true },
              { name: "due_days", label: "Invoices due after (days)", type: "number", required: true },
              { name: "grace_days", label: "Grace after the due date before suspension (days)", type: "number", required: true },
              { name: "terminate_after_days", label: "Ask staff to terminate after suspension (days)", type: "number", required: true },
              { name: "reminder_days_before", label: "Reminders before due (days, comma-separated)", type: "list", width: "half" },
              { name: "reminder_days_after", label: "Reminders after due (days, comma-separated)", type: "list", width: "half" },
            ]} />
          ) : <pre className="type-body-sm">{JSON.stringify(policy.data, null, 2)}</pre>}
          <p className="type-caption mt-3 text-ink-muted">Termination is never automatic: the billing run queues a job that a staff member must confirm.</p>
        </Section>
      ) : <p className="text-danger">{policy.problem.detail}</p>}

      <div className="grid gap-6 lg:grid-cols-2">
        <Section title="Exchange rates" description="Used for reporting and analytics only; invoices are charged in their own currency. The latest rate on or before a date applies, and the inverse is used when only the opposite pair exists.">
          {rates.ok ? (
            <Table caption="Exchange rates" head={["Pair", "Rate", "From", "Source"]} empty={rates.data.length ? undefined : "No rates yet."}>
              {rates.data.slice(0, 20).map((r) => <tr key={r.id}><td>1 {r.base} = </td><td className="tabular-nums">{r.rate} {r.quote}</td><td className="whitespace-nowrap">{formatDateTime(r.effective_at)}</td><td>{r.source}{r.note ? <span className="type-body-sm block text-ink-muted">{r.note}</span> : null}</td></tr>)}
            </Table>
          ) : <p className="text-danger">{rates.problem.detail}</p>}
          {can("billing.manage") ? (
            <div className="mt-4"><EntityForm area="billing" path="exchange-rates" method="POST" submitLabel="Add rate" resetOnSave initial={{ base: "USD", quote: "BDT" }} fields={[
              { name: "base", label: "1 unit of", type: "select", options: codes, width: "third" }, { name: "quote", label: "In", type: "select", options: codes, width: "third" },
              { name: "rate", label: "Rate", type: "text", required: true, width: "third" }, { name: "effective_at", label: "Effective from (blank = now)", type: "datetime", width: "half" },
              { name: "note", label: "Source or note", type: "text", width: "half" }]} /></div>
          ) : null}
        </Section>
        <Section title="Currencies" description="A currency in use (active subscriptions, balances or open invoices) cannot be switched off, nor can the default.">
          {currencies.ok ? (
            <Table caption="Currencies" head={["Currency", "Status", ""]}>
              {currencies.data.map((c) => (
                <tr key={c.code}><td>{c.code} · {c.name}</td><td>{c.enabled ? <Badge tone="success" dot>On</Badge> : <Badge tone="neutral">Off</Badge>}{c.default ? <Badge tone="info" className="ml-2">Default</Badge> : null}{c.in_use ? <Badge tone="warning" className="ml-2">In use</Badge> : null}</td>
                  <td>{can("system.settings") && !(c.enabled && (c.default || c.in_use)) ? <ActionButton area="billing" path={`currencies/${c.code.toLowerCase()}`} method="PATCH" body={{ enabled: !c.enabled }} label={c.enabled ? "Switch off" : "Switch on"} /> : null}</td></tr>
              ))}
            </Table>
          ) : <p className="text-danger">{currencies.problem.detail}</p>}
        </Section>
      </div>
    </>
  );
}
