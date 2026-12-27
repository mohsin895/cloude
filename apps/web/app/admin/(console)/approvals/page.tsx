import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { ApprovalActions } from "@/components/mgmt/ApprovalActions";
import { Pager, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { amt } from "@/lib/mgmt/format";
import type { Pagination } from "@/lib/mgmt/types";

export const metadata: Metadata = { title: "Approvals" };
export const dynamic = "force-dynamic";

type Row = { id: string; action: string; status: string; summary: string; amount: string | null; currency: string | null; requested_by: string | null; decided_by: string | null; decision_note: string | null; error: string | null; created_at: string; decided_at: string | null; expires_at: string; can_decide: boolean; can_cancel: boolean; result: Record<string, unknown> | null };
const ACTIONS: Record<string, string> = { "wallet.credit": "Account credit", "quotation.send": "Send quotation", "reseller.apply_discount": "Reseller discount" };

export default async function Approvals({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("approvals.view");
  const q = await searchParams;
  const view = q.view === "history" ? "history" : q.view === "mine" ? "mine" : "pending";
  const query = new URLSearchParams({ page: q.page ?? "1" });
  if (view === "pending") query.set("status", "pending");
  if (view === "history") query.set("status", "approved,executed,rejected,failed,expired,cancelled");
  if (view === "mine") query.set("mine", "1");
  const r = await backend<Row[]>(`/staff/mgmt/approvals?${query}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const tab = (v: string, label: string) => <Link key={v} href={v === "pending" ? "/admin/approvals" : `/admin/approvals?view=${v}`} aria-current={view === v ? "page" : undefined} className={`type-label inline-block border-b-2 px-3 py-2 ${view === v ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{label}</Link>;
  return (
    <>
      <PageHeader title="Approvals" description="Sensitive actions need a second person. Whoever asks cannot decide; the approver must hold the permission set in the policy. Approving runs the action at once, under the approver’s name, and everything is audited." action={me.permissions.includes("system.settings") ? <Link href="/admin/system#policies" className="type-label text-primary hover:underline">Edit approval policies</Link> : null} />
      <nav aria-label="Approval views" className="mb-5 flex gap-1 overflow-x-auto border-b border-line">{tab("pending", "Waiting")}{tab("mine", "My requests")}{tab("history", "History")}</nav>
      <Table caption="Approval requests" head={["Request", "Status", "Requested", "Decision"]} empty={r.data.length ? undefined : view === "pending" ? "Nothing is waiting for approval." : "No requests."}>
        {r.data.map((a) => (
          <tr key={a.id} data-testid="approval-row">
            <td><span className="type-label block text-ink">{ACTIONS[a.action] ?? a.action}</span><span className="type-body-sm block text-ink-muted">{a.summary}</span>
              {a.amount && a.currency ? <span className="type-body-sm block tabular-nums">{amt(a.amount, a.currency)}</span> : null}</td>
            <td><Status value={a.status} />{a.error ? <span className="type-body-sm block text-danger">{a.error}</span> : null}</td>
            <td className="type-body-sm text-ink-muted">{a.requested_by ?? "—"}<span className="block">{formatDateTime(a.created_at)}</span>{a.status === "pending" ? <span className="block">Expires {formatDateTime(a.expires_at)}</span> : null}</td>
            <td>{a.status === "pending" ? <ApprovalActions id={a.id} canDecide={a.can_decide} canCancel={a.can_cancel} /> : <span className="type-body-sm text-ink-muted">{a.decided_by ? `${a.decided_by}, ${formatDateTime(a.decided_at)}` : ""}{a.decision_note ? <span className="block">“{a.decision_note}”</span> : null}</span>}</td>
          </tr>
        ))}
      </Table>
      <Pager base="/admin/approvals" current={q} pagination={r.meta.pagination as Pagination | undefined} />
    </>
  );
}
