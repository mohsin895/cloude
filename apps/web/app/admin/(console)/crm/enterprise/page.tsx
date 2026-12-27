import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, SortHeader, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { amt } from "@/lib/mgmt/format";
import type { Pagination } from "@/lib/mgmt/types";

export const metadata: Metadata = { title: "Enterprise accounts" };
export const dynamic = "force-dynamic";

type Row = { id: string; organization_id: string; organization: string; tier: string; status: string; account_manager: string | null; contract_start: string | null; contract_end: string | null; days_to_renewal: number | null; committed_monthly: string | null; currency: string | null; current_monthly: string | null; payment_terms_days: number | null };

export default async function Enterprise({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("customers.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, sort: q.sort }).filter((e): e is [string, string] => Boolean(e[1])));
  const r = await backend<Row[]>(`/staff/mgmt/enterprise?${query}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <>
      <PageHeader title="Enterprise accounts" description="Contract records for key customers: tier, account manager, commitment and renewal date. These records support the team; they do not enforce a contract. Add one from a customer’s page." />
      <nav aria-label="Status" className="mb-4 flex gap-3">{["", "prospect", "active", "churned"].map((s) => <Link key={s || "all"} href={s ? `/admin/crm/enterprise?status=${s}` : "/admin/crm/enterprise"} aria-current={(q.status ?? "") === s ? "page" : undefined} className={`type-label rounded-md border px-3 py-1 ${(q.status ?? "") === s ? "border-primary bg-primary-soft text-primary-soft-ink" : "border-line text-ink-muted hover:text-ink"}`}>{s || "All"}</Link>)}</nav>
      <Table caption="Enterprise accounts" head={[<SortHeader key="o" label="Customer" field="organization" base="/admin/crm/enterprise" current={q} />, "Tier", "Status", "Account manager", <SortHeader key="c" label="Committed / month" field="committed_monthly" base="/admin/crm/enterprise" current={q} />, "Current / month", <SortHeader key="e" label="Contract ends" field="contract_end" base="/admin/crm/enterprise" current={q} />]} empty={r.data.length ? undefined : "No enterprise accounts."}>
        {r.data.map((e) => {
          const short = e.committed_monthly && e.current_monthly && Number(e.current_monthly) < Number(e.committed_monthly);
          return (
            <tr key={e.id}>
              <td><Link className="type-label text-primary hover:underline" href={`/admin/crm/${e.organization_id}`}>{e.organization}</Link></td><td>{e.tier}</td><td><Status value={e.status} /></td><td>{e.account_manager ?? "—"}</td>
              <td className="whitespace-nowrap tabular-nums">{e.currency ? amt(e.committed_monthly, e.currency) : "—"}</td>
              <td className="whitespace-nowrap tabular-nums">{e.currency ? amt(e.current_monthly, e.currency) : "—"}{short ? <span className="type-body-sm block text-warning">Below commitment</span> : null}</td>
              <td className="whitespace-nowrap">{formatDate(e.contract_end)}{e.days_to_renewal !== null ? <span className={`type-body-sm block ${e.days_to_renewal < 0 ? "text-danger" : e.days_to_renewal <= 60 ? "text-warning" : "text-ink-muted"}`}>{e.days_to_renewal < 0 ? `${-e.days_to_renewal} days ago` : `in ${e.days_to_renewal} days`}</span> : null}</td>
            </tr>
          );
        })}
      </Table>
      <Pager base="/admin/crm/enterprise" current={q} pagination={r.meta.pagination as Pagination | undefined} />
    </>
  );
}
