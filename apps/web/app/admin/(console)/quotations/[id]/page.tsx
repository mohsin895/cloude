import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { ActionButton } from "@/components/admin/EntityForm";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { QuotationForm } from "@/components/mgmt/QuotationForm";
import { Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { amt } from "@/lib/mgmt/format";

export const metadata: Metadata = { title: "Quotation" };
export const dynamic = "force-dynamic";

type Q = { id: string; number: string; organization_id: string; title: string; status: string; currency: string; valid_until: string | null; terms: string | null; internal_notes: string | null; subtotal: string; discount_total: string; total: string; sent_at: string | null; responded_at: string | null; approval_request_id: string | null; invoice_id: string | null; lines: { description: string; quantity: string; unit_amount: string; discount_percent: string; line_total: string }[] };

export default async function QuotationPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  if (!/^[0-9a-z]{26}$/.test(id)) notFound();
  const me = await requireStaff("quotes.manage");
  const r = await backend<Q>(`/staff/mgmt/quotations/${id}`, { auth: "staff" });
  if (!r.ok) return r.problem.status === 404 ? notFound() : <Unavailable detail={r.problem.detail} />;
  const q = r.data;
  const draft = q.status === "draft";
  return (
    <>
      <PageHeader title={q.number} description={<span className="flex flex-wrap items-center gap-2"><Status value={q.status} />{q.title}</span>}
        action={<span className="flex flex-wrap items-center gap-2">
          {draft ? <ActionButton area="mgmt" path={`quotations/${id}/submit`} label="Submit" variant="primary" confirm="Submit this quotation? If it is under the approval threshold it is sent to the customer now; otherwise it waits for a second person’s approval." /> : null}
          {q.status === "accepted" && me.permissions.includes("billing.manage") ? <ActionButton area="mgmt" path={`quotations/${id}/invoice`} label="Create invoice" variant="primary" confirm="Issue an invoice for the accepted quotation? This can be done once." /> : null}
          {["draft", "pending_approval", "sent"].includes(q.status) ? <ActionButton area="mgmt" path={`quotations/${id}/cancel`} label="Cancel quotation" confirm="Cancel this quotation?" /> : null}
          <Link href="/admin/quotations" className="type-label text-ink-muted hover:text-ink">All quotations</Link>
        </span>} />
      {q.status === "pending_approval" ? <p className="type-body-sm mb-5 rounded-md border border-line bg-surface-sunken p-3">Waiting for a second person to approve it. <Link className="text-primary hover:underline" href="/admin/approvals">Open approvals</Link></p> : null}
      {q.invoice_id ? <p className="type-body-sm mb-5"><Link className="text-primary hover:underline" href={`/admin/billing/invoices/${q.invoice_id}`}>View the invoice</Link></p> : null}
      <Section title="Lines" action={<Link className="type-label text-primary hover:underline" href={`/admin/crm/${q.organization_id}`}>Open customer</Link>}>
        <Table caption="Quotation lines" head={["Description", "Qty", "Unit", "Discount", "Line total"]} empty="No lines.">
          {q.lines.map((l, i) => <tr key={i}><td>{l.description}</td><td className="tabular-nums">{Number(l.quantity)}</td><td className="whitespace-nowrap tabular-nums">{amt(l.unit_amount, q.currency)}</td><td className="tabular-nums">{Number(l.discount_percent)}%</td><td className="whitespace-nowrap tabular-nums">{amt(l.line_total, q.currency)}</td></tr>)}
        </Table>
        <dl className="type-body-sm mt-4 ml-auto grid max-w-xs grid-cols-2 gap-y-1 text-right"><dt className="text-ink-muted">Subtotal</dt><dd className="tabular-nums">{amt(q.subtotal, q.currency)}</dd><dt className="text-ink-muted">Discounts</dt><dd className="tabular-nums">{amt(q.discount_total, q.currency)}</dd><dt className="type-label text-ink">Total</dt><dd className="type-label tabular-nums text-ink">{amt(q.total, q.currency)}</dd></dl>
        <p className="type-body-sm mt-3 text-ink-muted">Valid until {formatDate(q.valid_until)}{q.sent_at ? ` · sent ${formatDateTime(q.sent_at)}` : ""}{q.responded_at ? ` · answered ${formatDateTime(q.responded_at)}` : ""}. Taxes are added on the invoice.</p>
        {q.terms ? <p className="type-body-sm mt-3 whitespace-pre-wrap">{q.terms}</p> : null}
        {q.internal_notes ? <p className="type-body-sm mt-3 rounded-md bg-surface-sunken p-3"><span className="type-label block">Internal notes</span>{q.internal_notes}</p> : null}
      </Section>
      {draft ? <Section title="Edit draft"><div className="max-w-3xl"><QuotationForm id={id} initial={{ title: q.title, valid_until: q.valid_until, terms: q.terms, internal_notes: q.internal_notes, lines: q.lines.map((l) => ({ description: l.description, quantity: Number(l.quantity), unit_amount: l.unit_amount, discount_percent: Number(l.discount_percent) })) }} /></div></Section> : null}
    </>
  );
}
