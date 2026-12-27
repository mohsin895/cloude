import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm } from "@/components/admin/EntityForm";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Usage & metered prices" };
export const dynamic = "force-dynamic";

type Price = { id: string; plan: string; metric: string; label: string; unit: string; currency: string; unit_amount: string; included_quantity: string; effective_from: string; effective_to: string | null };

export default async function UsagePage() {
  const me = await requireStaff("billing.view");
  const manage = me.permissions.includes("billing.manage");
  const res = await backend<Price[]>("/staff/billing/metered-prices", { auth: "staff" });
  const plans = (res.ok ? (res.meta.plans as { id: string; name: string }[]) : []) ?? [];
  return (
    <>
      <PageHeader title="Usage & metered prices" description="Hourly servers are billed for the hours they run, at the plan’s hourly price. Other metered extras are billed above the included quantity at the price in force. Usage with no price is reported, never billed at a guess." />
      <FinanceNav active="/admin/billing/usage" permissions={me.permissions} />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Section title="Metered prices" description="A new price for the same plan, metric and currency closes the previous one; history is kept.">
          <Table caption="Metered prices" head={["Plan", "Metric", "Price", "Included", "In force"]} empty={res.data.length ? undefined : "No metered prices yet."}>
            {res.data.map((p) => <tr key={p.id}><td>{p.plan}</td><td>{p.label}<span className="type-body-sm block text-ink-muted">{p.metric}</span></td><td className="tabular-nums">{p.currency} {Number(p.unit_amount).toFixed(2)} / {p.unit}</td><td className="tabular-nums">{p.included_quantity} {p.unit}</td><td className="whitespace-nowrap">{formatDate(p.effective_from)} – {p.effective_to ? formatDate(p.effective_to) : "now"}</td></tr>)}
          </Table>
        </Section>
      )}
      {manage ? (
        <div className="grid gap-6 lg:grid-cols-2">
          <Section title="Add a metered price">
            <EntityForm area="billing" path="metered-prices" method="POST" submitLabel="Save price" resetOnSave initial={{ currency: "BDT" }} fields={[
              { name: "plan_id", label: "Plan", type: "select", options: plans.map((p) => ({ value: p.id, label: p.name })), required: true, width: "full" },
              { name: "metric", label: "Metric key", type: "text", required: true, placeholder: "backup_gb", width: "half" },
              { name: "label", label: "Shown on invoices as", type: "text", required: true, width: "half" },
              { name: "unit", label: "Unit", type: "text", required: true, placeholder: "GB", width: "third" },
              { name: "currency", label: "Currency", type: "select", options: [{ value: "BDT", label: "BDT" }, { value: "USD", label: "USD" }], width: "third" },
              { name: "unit_amount", label: "Price per unit", type: "money", required: true, width: "third" },
              { name: "included_quantity", label: "Included free", type: "number", width: "half" },
              { name: "effective_from", label: "From (blank = now)", type: "date", width: "half" }]} />
          </Section>
          <Section title="Record usage" description="For usage reported by hand or from a provider export. The key makes repeated imports safe: the same key is never counted twice.">
            <EntityForm area="billing" path="usage" method="POST" submitLabel="Record" resetOnSave fields={[
              { name: "subscription_id", label: "Subscription id", type: "text", required: true, width: "full" },
              { name: "metric", label: "Metric key", type: "text", required: true, width: "half" },
              { name: "quantity", label: "Quantity", type: "number", required: true, width: "half" },
              { name: "period_start", label: "From", type: "datetime", required: true, width: "half" },
              { name: "period_end", label: "To", type: "datetime", required: true, width: "half" },
              { name: "idempotency_key", label: "Unique key", type: "text", required: true, hint: "E.g. the provider’s record id.", width: "full" }]} />
          </Section>
        </div>
      ) : null}
    </>
  );
}
