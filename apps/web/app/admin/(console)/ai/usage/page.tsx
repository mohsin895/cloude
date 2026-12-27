import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { AiNav } from "@/components/admin/AiNav";
import { Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "AI usage & audit" };
export const dynamic = "force-dynamic";

type Usage = {
  days: number; by_day: { day: string; requests: number; tokens_in: number; tokens_out: number; cost: string }[];
  by_feature: { audience: string; feature: string; model_name: string | null; currency: string; requests: number; tokens_in: number; tokens_out: number; cost: string }[];
  by_status: Record<string, number>; top_organizations: { organization_id: string; requests: number; tokens: number; cost: string }[];
};
type Call = { id: string; tool: string; risk: string; action: string | null; status: string; error_code: string | null; duration_ms: number | null; audience: string | null; confirmed_by_type: string | null; created_at: string };

export default async function AiUsage() {
  const me = await requireStaff("ai.view");
  const [u, c] = await Promise.all([backend<Usage>("/staff/ai/usage?days=30", { auth: "staff" }), backend<Call[]>("/staff/ai/tool-calls", { auth: "staff" })]);
  if (!u.ok) return <Unavailable detail={u.problem.detail} />;
  const d = u.data;
  return (
    <>
      <PageHeader title="AI usage & audit" description={`Last ${d.days} days. Cost is calculated from the token counts each provider reports and the per-million prices you set on the model; it is an estimate, not an invoice.`} />
      <AiNav active="/admin/ai/usage" permissions={me.permissions} />
      <div className="mb-6 grid grid-cols-2 gap-3 md:grid-cols-4">
        {Object.entries(d.by_status).map(([k, v]) => <div key={k} className="rounded-xl border border-line bg-surface p-4"><p className="type-body-sm text-ink-muted">Calls: {k}</p><p className="type-heading-md text-ink">{v}</p></div>)}
      </div>
      <Section title="By feature and model" description="“blocked” calls were stopped by a usage limit before the model was contacted.">
        <Table caption="Usage by feature" head={["Audience", "Feature", "Model", "Requests", "Tokens in / out", "Cost"]} empty={d.by_feature.length ? undefined : "No AI calls yet."}>
          {d.by_feature.map((r, i) => <tr key={i}><td>{r.audience}</td><td>{r.feature}</td><td>{r.model_name ?? "—"}</td><td>{r.requests}</td><td>{r.tokens_in} / {r.tokens_out}</td><td>{r.cost} {r.currency}</td></tr>)}
        </Table>
      </Section>
      <Section title="By day">
        <Table caption="Usage by day" head={["Day", "Requests", "Tokens in / out", "Cost"]} empty={d.by_day.length ? undefined : "Nothing recorded."}>
          {d.by_day.map((r) => <tr key={r.day}><td>{r.day}</td><td>{r.requests}</td><td>{r.tokens_in} / {r.tokens_out}</td><td>{r.cost}</td></tr>)}
        </Table>
      </Section>
      <Section title="Tool-call audit trail" description="Every tool the assistant used, for whom, and the outcome. Reads store only metadata, never a copy of the data. Arguments are redacted.">
        {c.ok ? (
          <Table caption="Tool calls" head={["When", "Tool", "Kind", "Audience", "Status", "Decided by"]} empty={c.data.length ? undefined : "No tool calls yet."}>
            {c.data.map((t) => <tr key={t.id}><td className="type-body-sm text-ink-muted">{formatDateTime(t.created_at)}</td><td>{t.tool}{t.action ? <span className="type-body-sm block text-ink-muted">{t.action}</span> : null}</td><td>{t.risk}</td><td>{t.audience ?? "—"}</td><td><Status value={t.status} />{t.error_code ? <span className="type-body-sm block text-danger">{t.error_code}</span> : null}</td><td>{t.confirmed_by_type === "staff_users" ? "Staff" : t.confirmed_by_type === "users" ? "Customer" : "—"}</td></tr>)}
          </Table>
        ) : <Unavailable detail={c.problem.detail} />}
      </Section>
    </>
  );
}
