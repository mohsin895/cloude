import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { Back, KeyValues, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { ACTION_LABEL, type DomainOp } from "@/lib/domains/staff";

export const metadata: Metadata = { title: "Domain operation" };
export const dynamic = "force-dynamic";

type Log = { attempt: number; method: string; url: string; status_code: number | null; duration_ms: number | null; error: string | null; response_excerpt: string | null; created_at: string };
const AMBIGUOUS_ACTIONS = ["register", "transfer_in", "renew"];

export default async function OperationPage({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("services.view");
  const { id } = await params;
  const res = await backend<DomainOp & { logs: Log[]; params: unknown; result: unknown }>(`/staff/domains/operations/${id}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const o = res.data;
  const act = me.permissions.includes("domains.manage");
  const review = o.status === "needs_review";
  const ambiguous = review && AMBIGUOUS_ACTIONS.includes(o.action);
  return (
    <>
      <Back href="/admin/domains/operations" label="Operations" />
      <PageHeader title={`${ACTION_LABEL[o.action] ?? o.action}: ${o.fqdn}`} description={<span className="inline-flex items-center gap-2"><Status value={o.status} /><span>attempt {o.attempts}</span></span>} />
      <Section title="Details">
        <KeyValues items={[["Phase", o.phase ?? "—"], ["Registrar reference", o.registrar_ref ?? "—"], ["Created", formatDateTime(o.created_at)], ["Finished", o.finished_at ? formatDateTime(o.finished_at) : "—"], ["Next attempt", o.next_attempt_at ? formatDateTime(o.next_attempt_at) : "—"], ["Error", o.error ? `${o.error_kind ?? "error"}: ${o.error}` : "—"]]} />
        <p className="type-body-sm mt-4 text-ink-muted">Parameters (secrets and transfer codes redacted) and the registrar result:</p>
        <pre className="type-mono-sm mt-2 overflow-x-auto rounded-md bg-surface-sunken p-3">{JSON.stringify({ params: o.params, result: o.result }, null, 2)}</pre>
      </Section>
      {act && ["failed", "needs_review"].includes(o.status) ? (
        <Section title="What to do" description={ambiguous ? "The registrar may or may not have acted on this. Re-send is refused. Check the registrar’s own dashboard, then use “Re-check” to read it again, or abandon the change." : undefined}>
          <div className="flex flex-wrap items-start gap-3">
            {ambiguous ? <ActionButton area="domains" path={`operations/${o.id}/recheck`} label="Re-check with registrar" variant="secondary" /> : <ActionButton area="domains" path={`operations/${o.id}/retry`} label="Retry" variant="secondary" />}
            {o.action === "update_contacts" && review ? <ActionButton area="domains" path={`operations/${o.id}/apply-contact`} label="I changed it at the registrar: record it" confirm="Only do this after you have made the same change at the registrar." /> : null}
          </div>
          <div className="mt-4 max-w-xl"><EntityForm area="domains" path={`operations/${o.id}/abandon`} method="POST" submitLabel="Abandon this change" fields={[{ name: "note", label: "Why is this being abandoned?", type: "text", required: true, hint: "At least 5 characters. Recorded in the audit log." }]} /></div>
        </Section>
      ) : null}
      <Section title="Registrar calls">
        <Table caption="Operation log" head={["When", "Attempt", "Call", "Result"]} empty="No entries.">
          {o.logs.map((l, i) => <tr key={i}><td className="whitespace-nowrap">{formatDateTime(l.created_at)}</td><td>{l.attempt}</td><td className="type-mono-sm break-all">{l.method} {l.url}</td><td>{l.status_code ?? "—"}{l.duration_ms != null ? ` · ${l.duration_ms} ms` : ""}{l.error ? <span className="type-body-sm block text-danger">{l.error}</span> : null}</td></tr>)}
        </Table>
      </Section>
    </>
  );
}
