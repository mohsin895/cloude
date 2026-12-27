import type { Metadata } from "next";
import Link from "next/link";
import { EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Denied, Pager, SortHeader, Status, Table, Toolbar, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import { getActiveOrg, params, portal } from "@/lib/portal/org";
import type { Department, Pagination, TicketRow } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Support" };
const BASE = "/account/support";

export default async function SupportPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("support.view")) return <><PageHeader title="Support" /><Denied what="support tickets" /></>;
  const current = params(await searchParams, ["search", "status", "priority", "department", "sort", "page"]);
  const [res, depts] = await Promise.all([portal<TicketRow[]>(active.org.id, "support/tickets", { query: { ...current, per_page: 20 } }), portal<Department[]>(active.org.id, "support/departments")]);
  if (!res.ok) return <><PageHeader title="Support" /><Unavailable detail={res.problem.detail} /></>;
  const s = (label: string, field: string) => <SortHeader label={label} field={field} base={BASE} current={current} />;
  const canManage = Boolean(res.meta.can_manage);
  return (
    <>
      <PageHeader title="Support" description="Your organisation’s tickets with our team. Everyone in the organisation with support access sees the same tickets."
        action={canManage ? <Link href="/account/support/new" className="type-label inline-flex h-10 items-center rounded-md bg-primary px-4 text-primary-ink hover:opacity-90">New ticket</Link> : null} />
      <Toolbar base={BASE} current={current} search="Subject or ticket number" exportResource="tickets" filters={[
        { name: "status", label: "Status", options: [["active", "Open (all)"], ["awaiting_customer", "Waiting for you"], ["awaiting_staff", "Waiting for support"], ["resolved", "Resolved"], ["closed", "Closed"]].map(([value, label]) => ({ value: value!, label: label! })) },
        { name: "priority", label: "Priority", options: ["low", "normal", "high", "urgent"].map((v) => ({ value: v, label: v[0]!.toUpperCase() + v.slice(1) })) },
        ...(depts.ok ? [{ name: "department", label: "Department", options: depts.data.map((d) => ({ value: d.slug, label: d.name })) }] : []),
      ]} />
      <Table caption="Support tickets" head={["Subject", "Status", s("Priority", "priority"), "Department", s("Last activity", "updated_at")]}
        empty={<EmptyState icon={<Icon name="support" />} title="No tickets" description={canManage ? "Need help? Open a ticket and our team will reply here." : undefined} />}>
        {res.data.map((t) => (
          <tr key={t.id}>
            <td><Link href={`${BASE}/${t.id}`} className="type-label text-ink hover:underline">{t.subject}</Link><span className="type-body-sm block text-ink-muted">{t.number}</span></td>
            <td><Status value={t.status} /></td>
            <td><Status value={t.priority} dot={false} /></td>
            <td>{t.department}</td>
            <td className="whitespace-nowrap">{formatDateTime(t.last_activity_at)}</td>
          </tr>
        ))}
      </Table>
      <Pager base={BASE} current={current} pagination={res.meta.pagination as Pagination | undefined} />
    </>
  );
}
