import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton } from "@/components/admin/EntityForm";
import { StatementImport } from "@/components/admin/FinanceForms";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Integrity } from "@/lib/billing/types";

export const metadata: Metadata = { title: "Reconciliation" };
export const dynamic = "force-dynamic";

type Run = { id: string; gateway: string; statement_date: string; status: string; matched: number; unmatched: number; created_at: string };
type RunDetail = { id: string; statement_date: string; matched: number; unmatched: number; items: { id: string; gateway_txn_id: string; currency: string; amount: string; result: string; resolved_at: string | null; reference: string | null; local_amount: string | null }[] };
const RESULT: Record<string, [string, "success" | "warning" | "danger" | "neutral"]> = {
  matched: ["Matched", "success"], missing_local: ["Not in our records", "danger"], missing_gateway: ["Not on the statement", "warning"], amount_mismatch: ["Amount differs", "danger"],
};

export default async function ReconciliationPage({ searchParams }: { searchParams: Promise<{ run?: string }> }) {
  const me = await requireStaff("payments.view");
  const verify = me.permissions.includes("payments.verify");
  const runId = (await searchParams).run;
  const [integ, runs, run, gateways] = await Promise.all([
    backend<Integrity>("/staff/billing/reconciliation/integrity", { auth: "staff" }),
    backend<Run[]>("/staff/billing/reconciliation/statements", { auth: "staff" }),
    runId && /^[0-9a-z]{26}$/.test(runId) ? backend<RunDetail>(`/staff/billing/reconciliation/statements/${runId}`, { auth: "staff" }) : null,
    verify ? backend<{ code: string; name: string; driver: string }[]>("/staff/payment-gateways", { auth: "staff" }) : null,
  ]);
  return (
    <>
      <PageHeader title="Reconciliation" description="Two checks: the books against themselves (every entry balanced, receivables and balances matching the documents), and our verified payments against each gateway’s settlement statement." />
      <FinanceNav active="/admin/billing/reconciliation" permissions={me.permissions} />
      {integ.ok ? (
        <Section title="Books integrity" action={integ.data.ok ? <Badge tone="success" dot>All checks pass</Badge> : <Badge tone="danger" dot>Needs attention</Badge>}>
          <ul className="flex flex-col gap-3">{integ.data.checks.map((c) => (
            <li key={c.key}><p className="type-body-sm"><Badge tone={c.ok ? "success" : "danger"}>{c.ok ? "OK" : "Fail"}</Badge> <span className="text-ink">{c.label}</span> <span className="text-ink-muted">— {c.detail}</span></p>
              {!c.ok && c.rows.length ? <pre className="type-caption mt-1 max-h-40 overflow-auto rounded bg-surface-sunken p-2">{JSON.stringify(c.rows.slice(0, 10), null, 2)}</pre> : null}</li>
          ))}</ul>
        </Section>
      ) : <p className="text-danger">{integ.problem.detail}</p>}

      {run?.ok ? (
        <Section title={`Statement ${run.data.statement_date}`} description={`${run.data.matched} matched · ${run.data.unmatched} to look at`}>
          <Table caption="Statement lines" head={["Transaction", "Statement", "Ours", "Result", ""]}>
            {run.data.items.map((i) => (
              <tr key={i.id}><td className="font-mono">{i.gateway_txn_id}</td><td className="tabular-nums">{i.currency} {i.amount}</td><td className="tabular-nums">{i.local_amount ? `${i.reference} · ${i.local_amount}` : "—"}</td>
                <td><Badge tone={RESULT[i.result]?.[1] ?? "neutral"}>{RESULT[i.result]?.[0] ?? i.result}</Badge>{i.resolved_at ? <span className="type-body-sm ml-2 text-ink-muted">resolved</span> : null}</td>
                <td>{verify && i.result !== "matched" && !i.resolved_at ? <ActionButton area="billing" path={`reconciliation/items/${i.id}/resolve`} body={{ note: "Investigated and resolved from the reconciliation page" }} label="Mark resolved" /> : null}</td></tr>
            ))}
          </Table>
        </Section>
      ) : null}

      <div className="grid gap-6 lg:grid-cols-2">
        {verify && gateways?.ok ? <Section title="Import a settlement statement"><StatementImport gateways={gateways.data.filter((g) => g.driver !== "wallet")} /></Section> : null}
        <Section title="Past statements">
          {runs.ok ? (
            <Table caption="Statements" head={["Date", "Gateway", "Matched", "To check"]} empty={runs.data.length ? undefined : "None imported yet."}>
              {runs.data.map((r) => <tr key={r.id}><td><Link href={`/admin/billing/reconciliation?run=${r.id}`} className="text-primary underline">{r.statement_date}</Link><span className="type-body-sm block text-ink-muted">{formatDateTime(r.created_at)}</span></td><td>{r.gateway}</td><td className="tabular-nums">{r.matched}</td><td className="tabular-nums">{r.unmatched}</td></tr>)}
            </Table>
          ) : <p className="text-danger">{runs.problem.detail}</p>}
        </Section>
      </div>
    </>
  );
}
