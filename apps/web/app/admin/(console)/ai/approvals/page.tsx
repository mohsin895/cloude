import type { Metadata } from "next";
import { PageHeader } from "@/components/auth/PageHeader";
import { ActionButton } from "@/components/admin/EntityForm";
import { AiNav } from "@/components/admin/AiNav";
import { Status, Table } from "@/components/portal/Bits";
import { Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { ProposalCard } from "@/lib/ai/types";

export const metadata: Metadata = { title: "AI approvals" };
export const dynamic = "force-dynamic";

const ACTION_LABEL: Record<string, string> = { "ticket.triage": "Change ticket priority / department", "server.reboot": "Reboot a server", "ticket.create": "Open a ticket" };

export default async function Approvals() {
  const me = await requireStaff("ai.tools.approve");
  const r = await backend<(ProposalCard & { decision_note: string | null; error_code: string | null; created_at: string; executed_at: string | null })[]>("/staff/ai/proposals", { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <>
      <PageHeader title="AI approvals" description="The assistant can only propose. Approving runs the platform’s own validated operation under your name, after re-checking your permission, the action policy and the daily cap. Everything here is audited." />
      <AiNav active="/admin/ai/approvals" permissions={me.permissions} />
      <Table caption="Proposals" head={["Proposal", "Status", "Raised", "Decision"]} empty={r.data.length ? undefined : "No proposals yet."}>
        {r.data.map((p) => (
          <tr key={p.id} data-testid="proposal-row">
            <td><span className="block font-medium text-ink">{ACTION_LABEL[p.action] ?? p.action}</span><span className="type-body-sm block text-ink-muted">{p.summary}</span>
              {p.status === "proposed" && p.policy_enabled === false ? <span className="type-body-sm block text-warning">This action is switched off by policy: approving will be refused until an administrator enables it.</span> : null}</td>
            <td><Status value={p.status} />{p.error_code ? <span className="type-body-sm block text-danger">{p.error_code}</span> : null}</td>
            <td className="type-body-sm text-ink-muted">{formatDateTime(p.created_at)}{p.expires_at && p.status === "proposed" ? <span className="block">Expires {formatDateTime(p.expires_at)}</span> : null}</td>
            <td>{p.status === "proposed" ? (
              <span className="flex flex-wrap gap-2">
                <ActionButton area="ai" path={`proposals/${p.id}/approve`} label="Approve" variant="primary" confirm={`Approve: ${p.summary}\n\nThis will be carried out now under your name.`} />
                <ActionButton area="ai" path={`proposals/${p.id}/reject`} label="Reject" />
              </span>
            ) : <span className="type-body-sm text-ink-muted">{p.decision_note ?? ""}</span>}</td>
          </tr>
        ))}
      </Table>
    </>
  );
}
