import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Back, KeyValues, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { StaffOperation } from "@/lib/compute/staff";

export const metadata: Metadata = { title: "Operation" };
export const dynamic = "force-dynamic";

type Log = { attempt: number; method: string; url: string; status_code: number | null; duration_ms: number | null; error: string | null; response_excerpt: string | null; created_at: string };

export default async function OperationPage({ params }: { params: Promise<{ id: string }> }) {
  await requireStaff("services.view");
  const { id } = await params;
  const res = await backend<StaffOperation & { logs: Log[] }>(`/staff/compute/operations/${id}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const o = res.data;
  return (
    <>
      <Back href="/admin/compute/operations" label="Operations" />
      <PageHeader title={o.label} description={<span className="inline-flex items-center gap-2"><Status value={o.status} /><span>attempt {o.attempts}/{o.max_attempts ?? "—"}</span></span>} />
      <Section title="Details">
        <KeyValues items={[["Stage", o.stage ?? "—"], ["Requested by", `${o.requested_by ?? "system"}${o.request_ip ? ` from ${o.request_ip}` : ""}`], ["Created", formatDateTime(o.created_at)], ["Finished", o.finished_at ? formatDateTime(o.finished_at) : "—"],
          ["Deadline", o.deadline_at ? formatDateTime(o.deadline_at) : "—"], ["Error", o.error ? `${o.error_kind}: ${o.error}` : "—"]]} />
        <p className="type-body-sm mt-4 text-ink-muted">Parameters (secrets redacted) and the provider result:</p>
        <pre className="type-mono-sm mt-2 overflow-x-auto rounded-md bg-surface-sunken p-3">{JSON.stringify({ params: o.params, result: o.result }, null, 2)}</pre>
      </Section>
      <Section title="Log">
        <Table caption="Operation log" head={["When", "Attempt", "Provider call", "Result"]} empty="No entries.">
          {o.logs.map((l, i) => <tr key={i}><td className="whitespace-nowrap">{formatDateTime(l.created_at)}</td><td>{l.attempt}</td><td className="type-mono-sm break-all">{l.method} {l.url}</td><td>{l.status_code ?? "—"}{l.duration_ms != null ? ` · ${l.duration_ms} ms` : ""}{l.error ? <span className="type-body-sm block text-danger">{l.error}</span> : null}</td></tr>)}
        </Table>
      </Section>
    </>
  );
}
