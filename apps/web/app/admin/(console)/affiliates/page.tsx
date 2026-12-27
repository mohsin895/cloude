import type { Metadata } from "next";
import Link from "next/link";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Pager, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { amt, num } from "@/lib/mgmt/format";
import type { Pagination } from "@/lib/mgmt/types";

export const metadata: Metadata = { title: "Affiliate finance" };
export const dynamic = "force-dynamic";
type Sum = { status: string; currency: string; n: number; amount: string };
type Commission = { id: string; status: string; currency: string; amount: string; created_at: string; affiliate: string; affiliate_id: string; order_number: string | null; affiliate_payout_id: string | null };
type Payout = { id: string; status: string; currency: string; amount: string; reference: string | null; paid_at: string | null; created_at: string; affiliate: string; affiliate_id: string };

export default async function Affiliates({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("affiliates.manage");
  const q = await searchParams;
  const [o, c, p] = await Promise.all([
    backend<{ commissions: Sum[]; payouts: Sum[]; affiliates: Record<string, number>; referrals: number; window_months: number }>("/staff/mgmt/affiliate-finance/overview", { auth: "staff" }),
    backend<Commission[]>(`/staff/mgmt/affiliate-finance/commissions?${new URLSearchParams({ page: q.page ?? "1", ...(q.status ? { status: q.status } : {}) })}`, { auth: "staff" }),
    backend<Payout[]>("/staff/mgmt/affiliate-finance/payouts?per_page=15", { auth: "staff" }),
  ]);
  if (!o.ok) return <Unavailable detail={o.problem.detail} />;
  return (
    <>
      <PageHeader title="Affiliate finance" description={`A commission accrues on the net amount of a referred customer’s paid orders for ${o.data.window_months} months after the referral. Approve commissions, bundle approved ones into a payout, pay outside the platform, then record the bank reference. No money moves from here.`} action={<Link className="type-label text-primary hover:underline" href="/admin/manage/affiliates">Affiliate records</Link>} />
      <div className="mb-8 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {[["Affiliates", Object.entries(o.data.affiliates).map(([k, v]) => `${v} ${k}`).join(" · ") || "None"], ["Referrals", num(o.data.referrals)],
          ["Commissions owed", o.data.commissions.filter((x) => ["pending", "approved"].includes(x.status)).map((x) => `${amt(x.amount, x.currency)} ${x.status}`).join(" · ") || "None"],
          ["Paid out", o.data.payouts.filter((x) => x.status === "paid").map((x) => amt(x.amount, x.currency)).join(" · ") || "Nothing yet"]].map(([k, v]) => <div key={k} className="rounded-lg border border-line bg-surface p-4"><p className="type-body-sm text-ink-muted">{k}</p><p className="type-label mt-1 text-ink">{v}</p></div>)}
      </div>
      <Section title="Commissions" action={<ActionButton area="mgmt" path="affiliate-finance/accrue" label="Run accrual now" confirm="Record commissions for paid orders that have none yet? It is safe to repeat; it also runs every night." />}>
        <nav aria-label="Status" className="mb-3 flex flex-wrap gap-2">{["", "pending", "approved", "paid", "reversed"].map((s) => <Link key={s || "all"} href={s ? `/admin/affiliates?status=${s}` : "/admin/affiliates"} aria-current={(q.status ?? "") === s ? "page" : undefined} className={`type-label rounded-md border px-3 py-1 ${(q.status ?? "") === s ? "border-primary bg-primary-soft text-primary-soft-ink" : "border-line text-ink-muted hover:text-ink"}`}>{s || "All"}</Link>)}</nav>
        {!c.ok ? <Unavailable detail={c.problem.detail} /> : (
          <>
            <Table caption="Commissions" head={["Affiliate", "Order", "Amount", "Status", "Accrued", <span key="a" className="sr-only">Actions</span>]} empty={c.data.length ? undefined : "No commissions."}>
              {c.data.map((x) => (
                <tr key={x.id}><td>{x.affiliate}</td><td>{x.order_number ?? "—"}</td><td className="whitespace-nowrap tabular-nums">{amt(x.amount, x.currency)}</td><td><Status value={x.status} /></td><td className="whitespace-nowrap">{formatDate(x.created_at)}</td>
                  <td className="text-right"><span className="inline-flex gap-2">
                    {x.status === "pending" ? <ActionButton area="mgmt" path={`affiliate-finance/commissions/${x.id}/decide`} body={{ to: "approved" }} label="Approve" /> : null}
                    {x.status === "approved" && !x.affiliate_payout_id ? <ActionButton area="mgmt" path="affiliate-finance/payouts" body={{ affiliate_id: x.affiliate_id, currency: x.currency }} label="Create payout" confirm={`Bundle every approved ${x.currency} commission of ${x.affiliate} into one payout?`} /> : null}
                    {["pending", "approved"].includes(x.status) && !x.affiliate_payout_id ? <ActionButton area="mgmt" path={`affiliate-finance/commissions/${x.id}/decide`} body={{ to: "reversed" }} label="Reverse" confirm="Reverse this commission? It will not be paid." /> : null}
                  </span></td></tr>
              ))}
            </Table>
            <Pager base="/admin/affiliates" current={q} pagination={c.meta.pagination as Pagination | undefined} />
          </>
        )}
      </Section>
      <Section title="Payouts" description="Bundles all of one affiliate’s approved commissions in one currency.">
        {p.ok ? (
          <Table caption="Payouts" head={["Affiliate", "Amount", "Status", "Reference", "Created", <span key="a" className="sr-only">Actions</span>]} empty={p.data.length ? undefined : "No payouts yet."}>
            {p.data.map((x) => (
              <tr key={x.id}><td>{x.affiliate}</td><td className="whitespace-nowrap tabular-nums">{amt(x.amount, x.currency)}</td><td><Status value={x.status} /></td><td>{x.reference ?? "—"}{x.paid_at ? <span className="type-body-sm block text-ink-muted">{formatDateTime(x.paid_at)}</span> : null}</td><td className="whitespace-nowrap">{formatDate(x.created_at)}</td>
                <td className="text-right">{x.status === "approved" ? <span className="flex flex-col items-end gap-2"><div className="w-56"><EntityForm area="mgmt" path={`affiliate-finance/payouts/${x.id}/paid`} method="POST" submitLabel="Mark paid" fields={[{ name: "reference", label: "Bank or wallet reference", type: "text", required: true }]} /></div><ActionButton area="mgmt" path={`affiliate-finance/payouts/${x.id}/reject`} label="Reject payout" confirm="Reject this payout? Its commissions become payable again." /></span> : null}</td></tr>
            ))}
          </Table>
        ) : <Unavailable detail={p.problem.detail} />}
        <div className="mt-6 max-w-xl"><h3 className="type-label mb-2 text-ink">Create a payout</h3>
          <EntityForm area="mgmt" path="affiliate-finance/payouts" method="POST" resetOnSave submitLabel="Create payout" fields={[{ name: "affiliate_id", label: "Affiliate ID", type: "text", required: true, width: "half" }, { name: "currency", label: "Currency", type: "select", required: true, options: ["BDT", "USD"].map((v) => ({ value: v, label: v })), width: "half" }]} /></div>
      </Section>
    </>
  );
}
