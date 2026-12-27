import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton } from "@/components/admin/EntityForm";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Billing runs" };
export const dynamic = "force-dynamic";

type Run = { job: string; period: string; status: string; processed: number; failures: number; error: string | null; started_at: string; finished_at: string | null };
const JOB: Record<string, string> = { accrue_hourly: "Hourly usage", apply_schedules: "Scheduled changes", renewals: "Renewal invoices", usage_invoices: "Usage invoices", recurring_invoices: "Recurring invoices", dunning: "Reminders & suspension" };

export default async function RunsPage() {
  const me = await requireStaff("billing.view");
  const res = await backend<Run[]>("/staff/billing/runs", { auth: "staff" });
  return (
    <>
      <PageHeader title="Billing runs" description="The billing job runs every hour (at five past). Each step runs at most once per hour, and every step is idempotent: re-running it never raises a second invoice or charge." />
      <FinanceNav active="/admin/billing/runs" permissions={me.permissions} />
      {me.permissions.includes("billing.manage") ? <Section title="Run now" description="Runs the steps that have not run this hour."><ActionButton area="billing" path="runs" label="Run billing now" variant="secondary" confirm="Run the billing job now? Steps already run this hour are skipped." /></Section> : null}
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Table caption="Billing runs" head={["Started", "Step", "Hour (UTC)", "Processed", "Status"]} empty={res.data.length ? undefined : "The billing job has not run yet."}>
          {res.data.map((r, k) => (
            <tr key={k}><td className="whitespace-nowrap">{formatDateTime(r.started_at)}</td><td>{JOB[r.job] ?? r.job}</td><td className="font-mono">{r.period}</td><td className="tabular-nums">{r.processed}{r.failures ? ` (${r.failures} failed)` : ""}</td>
              <td><Badge tone={r.status === "completed" ? "success" : r.status === "failed" ? "danger" : "warning"}>{r.status}</Badge>{r.error ? <span className="type-body-sm block text-danger">{r.error}</span> : null}</td></tr>
          ))}
        </Table>
      )}
    </>
  );
}
