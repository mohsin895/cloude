import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { HostingNav } from "@/components/admin/HostingNav";
import { Back, KeyValues, Status } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { HostingOperation } from "@/lib/hosting/types";

export const metadata: Metadata = { title: "Operation" };
export const dynamic = "force-dynamic";

type Log = { attempt: number; method: string; url: string; status_code: number | null; duration_ms: number; request_excerpt: string | null; response_excerpt: string | null; error: string | null; at: string };

export default async function OperationPage({ params }: { params: Promise<{ id: string }> }) {
  await requireStaff("services.view");
  const { id } = await params;
  const res = await backend<HostingOperation & { logs: Log[] }>(`/staff/hosting/operations/${encodeURIComponent(id)}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const o = res.data;
  return (
    <>
      <Back href="/admin/hosting/operations" label="Operations" />
      <PageHeader title={o.label} description={<span className="inline-flex items-center gap-2"><Status value={o.status} />{o.server}</span>} />
      <HostingNav active="/admin/hosting/operations" />
      <Section title="Summary">
        <KeyValues items={[["Started", formatDateTime(o.created_at)], ["Finished", o.finished_at ? formatDateTime(o.finished_at) : "—"], ["Attempts", `${o.attempts} of ${o.max_attempts}`],
          ["Next attempt", o.next_attempt_at ? formatDateTime(o.next_attempt_at) : "—"], ["Error", o.error ?? "—"], ["Input (secrets removed)", <code key="p" className="type-mono-sm break-all">{JSON.stringify(o.params)}</code>],
          ["Result", <code key="r" className="type-mono-sm break-all">{JSON.stringify(o.result)}</code>]]} />
      </Section>
      <Section title="HTTP calls" description="One row per request to the panel. Passwords, keys and certificates are removed before anything is stored.">
        <ol className="flex flex-col gap-3">{o.logs.map((l, i) => (
          <li key={i} className="rounded-lg border border-line p-3">
            <p className="type-label text-ink">Attempt {l.attempt} · {l.method} <span className="type-mono-sm">{l.url}</span> · {l.status_code ?? "no response"} · {l.duration_ms} ms <span className="type-body-sm font-normal text-ink-muted">{formatDateTime(l.at)}</span></p>
            {l.error ? <p className="type-body-sm text-danger">{l.error}</p> : null}
            {l.request_excerpt ? <pre className="type-caption mt-2 max-h-40 overflow-auto rounded bg-surface-sunken p-2">{l.request_excerpt}</pre> : null}
            {l.response_excerpt ? <pre className="type-caption mt-2 max-h-40 overflow-auto rounded bg-surface-sunken p-2">{l.response_excerpt}</pre> : null}
          </li>
        ))}</ol>
        {o.logs.length === 0 ? <p className="type-body-sm text-ink-muted">No HTTP calls recorded.</p> : null}
      </Section>
    </>
  );
}
