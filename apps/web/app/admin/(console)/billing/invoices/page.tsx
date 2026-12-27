import type { Metadata } from "next";
import Link from "next/link";
import { buttonVariants } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { KIND_LABEL, type AdminInvoiceRow } from "@/lib/billing/types";
import { money } from "@/lib/portal/format";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Invoices" };
export const dynamic = "force-dynamic";

const STATUSES = ["draft", "unpaid", "partially_paid", "overdue", "paid", "refunded", "void"];

export default async function AdminInvoices({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("billing.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, kind: q.kind, q: q.q, organization_id: q.organization_id, from: q.from, to: q.to }).filter((e): e is [string, string] => Boolean(e[1])));
  const res = await backend<AdminInvoiceRow[]>(`/staff/billing/invoices?${query}`, { auth: "staff" });
  return (
    <>
      <PageHeader title="Invoices" description="Issued invoices are never edited. Corrections are credit notes or a void, which posts a reversing entry." action={me.permissions.includes("billing.manage") ? <Link href="/admin/billing/invoices/new" className={buttonVariants({ size: "sm" })}>New invoice</Link> : null} />
      <FinanceNav active="/admin/billing/invoices" permissions={me.permissions} />
      <form className="mb-4 flex flex-wrap items-end gap-3" action="/admin/billing/invoices">
        <label className="type-body-sm flex flex-col gap-1">Search<input name="q" defaultValue={q.q ?? ""} placeholder="Number or customer" className="h-10 w-64 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">Status<select name="status" defaultValue={q.status ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{STATUSES.map((s) => <option key={s} value={s}>{s.replace("_", " ")}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">Type<select name="kind" defaultValue={q.kind ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{Object.entries(KIND_LABEL).map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">Issued from<input type="date" name="from" defaultValue={q.from ?? ""} className="h-10 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">to<input type="date" name="to" defaultValue={q.to ?? ""} className="h-10 rounded-md border border-line bg-surface px-3" /></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
        {query.toString() ? <Link href="/admin/billing/invoices" className="type-body-sm text-ink-muted hover:text-ink">Clear</Link> : null}
      </form>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Invoices" head={["Invoice", "Customer", "Type", "Issued", "Due", "Total", "Balance", "Status"]} empty={res.data.length ? undefined : "No invoices match."}>
            {res.data.map((i) => (
              <tr key={i.id}>
                <td><Link href={`/admin/billing/invoices/${i.id}`} className="type-label text-primary hover:underline">{i.number ?? "Draft"}</Link></td>
                <td>{i.organization}</td><td>{KIND_LABEL[i.kind] ?? i.kind}</td>
                <td className="whitespace-nowrap">{formatDate(i.issued_at)}</td><td className="whitespace-nowrap">{formatDate(i.due_at)}</td>
                <td className="whitespace-nowrap tabular-nums">{money(i.total_minor, i.currency)}</td><td className="whitespace-nowrap tabular-nums">{money(i.balance_minor, i.currency)}</td>
                <td><Status value={i.status} /></td>
              </tr>
            ))}
          </Table>
          <Pager base="/admin/billing/invoices" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}
