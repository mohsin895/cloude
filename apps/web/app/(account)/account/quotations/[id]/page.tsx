import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Denied, Status, Table, Unavailable } from "@/components/portal/Bits";
import { formatDate } from "@/lib/auth/format";
import { amt } from "@/lib/mgmt/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import { QuotationRespond } from "../QuotationRespond";

export const metadata: Metadata = { title: "Quotation" };
type Q = { id: string; number: string; title: string; status: string; currency: string; total: string; subtotal: string; discount_total: string; valid_until: string | null; sent_at: string | null; terms: string | null; can_respond: boolean;
  lines: { description: string; quantity: string; unit_amount: string; discount_percent: string; line_total: string }[] };

export default async function QuotationPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  if (!/^[0-9A-Za-z]{20,32}$/.test(id)) notFound();
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view")) return <><PageHeader title="Quotation" /><Denied what="quotations" /></>;
  const res = await portal<Q>(active.org.id, `quotations/${id}`);
  if (!res.ok) return res.problem.status === 404 ? notFound() : <><PageHeader title="Quotation" /><Unavailable detail={res.problem.detail} /></>;
  const q = res.data;
  const canRespond = q.can_respond && active.can("billing.manage");
  return (
    <>
      <PageHeader title={q.title} description={`${q.number} · valid until ${q.valid_until ? formatDate(q.valid_until) : "further notice"}`} action={<span className="flex items-center gap-3"><Status value={q.status} /><Link href="/account/quotations" className="type-label text-ink-muted hover:text-ink">All quotations</Link></span>} />
      <Table caption="Quotation lines" head={["Description", "Qty", "Unit price", "Discount", "Line total"]}>
        {q.lines.map((l, i) => <tr key={i}><td>{l.description}</td><td className="tabular-nums">{Number(l.quantity)}</td><td className="whitespace-nowrap tabular-nums">{amt(l.unit_amount, q.currency)}</td><td className="tabular-nums">{Number(l.discount_percent) ? `${Number(l.discount_percent)}%` : "—"}</td><td className="whitespace-nowrap tabular-nums">{amt(l.line_total, q.currency)}</td></tr>)}
      </Table>
      <dl className="mt-4 ml-auto grid max-w-xs grid-cols-2 gap-x-6 gap-y-1 type-body-md">
        <dt className="text-ink-muted">Subtotal</dt><dd className="text-right tabular-nums">{amt(q.subtotal, q.currency)}</dd>
        <dt className="text-ink-muted">Discounts</dt><dd className="text-right tabular-nums">{amt(q.discount_total, q.currency)}</dd>
        <dt className="type-label text-ink">Total</dt><dd className="type-label text-right tabular-nums text-ink">{amt(q.total, q.currency)}</dd>
      </dl>
      <p className="type-body-sm mt-2 text-right text-ink-muted">Tax, if any, is added on the invoice.</p>
      {q.terms ? <Section title="Terms"><p className="type-body-md whitespace-pre-line text-ink-muted">{q.terms}</p></Section> : null}
      {q.status === "accepted" || q.status === "invoiced" ? <Notice tone="success" className="mt-6">Accepted. Our team will invoice you; nothing is charged by accepting.</Notice> : null}
      {q.status === "declined" ? <Notice tone="warning" className="mt-6">You declined this quotation.</Notice> : null}
      {q.status === "expired" ? <Notice tone="warning" className="mt-6">This quotation has expired. Ask our team for a new one.</Notice> : null}
      {canRespond ? <Section title="Your decision"><QuotationRespond id={q.id} /></Section> : q.can_respond ? <p className="type-body-sm mt-6 text-ink-muted">Only a member who can manage billing can accept or decline.</p> : null}
    </>
  );
}
