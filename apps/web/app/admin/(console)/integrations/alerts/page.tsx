import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, Status, Table, Unavailable } from "@/components/portal/Bits";
import { ActionButton } from "@/components/admin/EntityForm";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { AlertRow, Pagination } from "@/lib/integrations/types";
import { IntegrationsNav } from "../IntegrationsNav";

export const metadata: Metadata = { title: "Integration alerts" };
export const dynamic = "force-dynamic";

export default async function Alerts({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("integrations.view");
  const q = await searchParams;
  const status = q.status === "all" ? "open,acknowledged,resolved" : q.status === "resolved" ? "resolved" : "";
  const r = await backend<AlertRow[]>(`/staff/integrations/alerts?${new URLSearchParams({ ...(status ? { status } : {}), ...(q.page ? { page: q.page } : {}) })}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const manage = me.permissions.includes("integrations.manage");
  return (
    <>
      <PageHeader title="Integration alerts" description="Raised when a connection goes down or recovers, or a webhook endpoint is switched off. Staff with the integrations permission are also notified." />
      <IntegrationsNav current="/alerts" />
      <nav aria-label="Filter" className="mb-4 flex gap-2">{[["", "Open"], ["resolved", "Resolved"], ["all", "All"]].map(([v, l]) => <Link key={v} href={`/admin/integrations/alerts${v ? `?status=${v}` : ""}`} aria-current={(q.status ?? "") === v ? "page" : undefined} className={`type-label rounded-md border px-3 py-1 ${(q.status ?? "") === v ? "border-primary bg-primary-soft text-ink" : "border-line text-ink-muted hover:text-ink"}`}>{l}</Link>)}</nav>
      <Table caption="Alerts" head={["Opened", "Severity", "Connection", "Message", "State", ""]} empty={r.data.length ? undefined : "No alerts here."}>
        {r.data.map((a) => (
          <tr key={a.id}>
            <td className="whitespace-nowrap">{formatDateTime(a.opened_at)}</td>
            <td><Status value={a.severity} /></td>
            <td>{a.connection_id ? <Link className="text-primary hover:underline" href={`/admin/integrations/connections/${a.connection_id}`}>{a.connection}</Link> : "Platform"}</td>
            <td className="type-body-sm max-w-md">{a.message}</td>
            <td><Status value={a.status} /></td>
            <td className="whitespace-nowrap">{manage && a.status !== "resolved" ? <span className="flex gap-2">{a.status === "open" ? <ActionButton area="integrations" label="Acknowledge" path={`alerts/${a.id}/acknowledge`} method="POST" variant="secondary" /> : null}<ActionButton area="integrations" label="Resolve" path={`alerts/${a.id}/resolve`} method="POST" variant="secondary" /></span> : null}</td>
          </tr>
        ))}
      </Table>
      <Pager base="/admin/integrations/alerts" current={q} pagination={(r.meta as { pagination?: Pagination } | undefined)?.pagination} />
    </>
  );
}
