import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge, buttonVariants } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Back, KeyValues, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { KIND_LABEL, type AdminInvoice } from "@/lib/billing/types";
import { money } from "@/lib/portal/format";

export const metadata: Metadata = { title: "Invoice" };
export const dynamic = "force-dynamic";

const reason: FieldDef[] = [{ name: "reason", label: "Reason (recorded in the activity log)", type: "textarea", required: true }];

export default async function AdminInvoicePage({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("billing.view");
  const can = (p: string) => me.permissions.includes(p);
  const { id } = await params;
  const res = await backend<AdminInvoice>(`/staff/billing/invoices/${encodeURIComponent(id)}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const i = res.data;
  const m = (v: number) => money(v, i.currency);
  const open = ["unpaid", "partially_paid", "overdue"].includes(i.status);
  const manage = can("billing.manage");

  return (
    <>
      <Back href="/admin/billing/invoices" label="Invoices" />
      <PageHeader title={i.number ? `Invoice ${i.number}` : "Draft invoice"}
        description={<span className="inline-flex flex-wrap items-center gap-2"><Status value={i.status} /><span>{KIND_LABEL[i.kind] ?? i.kind}</span>{i.organization ? <span>· {i.organization.name}</span> : null}</span>}
        action={<a href={`/admin/billing-document?id=${i.id}`} className={buttonVariants({ variant: "secondary", size: "sm" })}>PDF</a>} />
      <FinanceNav active="/admin/billing/invoices" permissions={me.permissions} />

      <div className="grid gap-6 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <Section title="Summary">
            <KeyValues items={[
              ["Total", m(i.total_minor)], ["Balance", m(i.balance_minor)], ["Paid", m(i.paid_minor)], ["Credited", m(i.credited_minor)],
              ["Issued", formatDateTime(i.issued_at)], ["Due", formatDate(i.due_at)],
              ["Period", i.period_start ? `${formatDate(i.period_start)} – ${formatDate(i.period_end)}` : "—"],
              ["Emailed", i.sent_at ? formatDateTime(i.sent_at) : "Not yet"],
              ["Customer", i.organization ? <Link key="o" href={`/admin/billing/wallets/${i.organization.id}`} className="text-primary underline">{i.organization.name}</Link> : "—"],
              ["Links", <span key="l">{i.order_id ? <Link href={`/admin/orders/${i.order_id}`} className="mr-3 underline">Order</Link> : null}{i.subscription_id ? <Link href={`/admin/billing/subscriptions/${i.subscription_id}`} className="underline">Subscription</Link> : null}</span>],
              ...(i.fx_rate ? [["FX rate to " + (i.reporting_currency ?? ""), i.fx_rate] as [string, string]] : []),
              ...(i.reminders.length ? [["Reminders sent", i.reminders.join(", ")] as [string, string]] : []),
            ]} />
          </Section>
          <Section title="Lines">
            <Table caption="Invoice lines" head={["Description", "Qty", "Unit", "Tax", "Total", "Account"]}>
              {i.lines.map((l) => (
                <tr key={l.id}><td>{l.description}{l.period_start ? <span className="type-body-sm block text-ink-muted">{formatDate(l.period_start)} – {formatDate(l.period_end)}</span> : null}</td>
                  <td className="tabular-nums">{l.quantity}</td><td className="tabular-nums">{m(l.unit_amount_minor)}</td>
                  <td className="tabular-nums">{m(l.tax_minor)}<span className="type-body-sm block text-ink-muted">{l.tax_name ?? "Tax"} {Number(l.tax_rate_percent)}%{l.tax_inclusive ? " incl." : ""}</span></td>
                  <td className="tabular-nums">{m(l.total_minor)}</td><td>{l.revenue_account ?? "—"}</td></tr>
              ))}
            </Table>
            {i.tax_breakdown.length ? <p className="type-body-sm mt-3 text-ink-muted">Tax: {i.tax_breakdown.map((t) => `${t.name} ${t.rate_percent}% on ${m(t.taxable_minor)} = ${m(t.tax_minor)}`).join(" · ")}</p> : null}
          </Section>
          <Section title="Payments and refunds">
            {i.payments.length === 0 ? <p className="type-body-sm text-ink-muted">No payments yet.</p> : (
              <ul className="flex flex-col gap-3">{i.payments.map((p) => (
                <li key={p.id} className={`rounded-xl border p-4 ${p.needs_review ? "border-warning" : "border-line"}`}>
                  <div className="flex flex-wrap justify-between gap-2">
                    <p className="type-label text-ink">{p.gateway} · {p.reference}{p.customer_reference ? ` · customer ref ${p.customer_reference}` : ""}</p>
                    <span className="flex items-center gap-2"><span className="tabular-nums">{m(p.amount_minor)}</span><Status value={p.status} /></span>
                  </div>
                  {p.verified_at ? <p className="type-body-sm text-ink-muted">Verified {formatDateTime(p.verified_at)} by {p.verification_method}</p> : null}
                  {p.order_id ? <p className="type-body-sm text-ink-muted">Order payment — manage it from the order.</p> : null}
                  {!p.order_id && p.method === "bank_transfer" && ["initiated", "pending"].includes(p.status) && can("payments.verify") ? (
                    <details className="mt-2"><summary className="type-label cursor-pointer text-primary">Confirm or reject the transfer</summary>
                      <div className="mt-3 grid gap-4 md:grid-cols-2">
                        <EntityForm area="billing" path={`invoices/${i.id}/payments/${p.id}/confirm`} method="POST" submitLabel="Confirm payment" initial={{ amount_minor: p.amount_minor }} fields={[
                          { name: "amount_minor", label: `Amount received (${i.currency})`, type: "minor", required: true }, { name: "bank_reference", label: "Bank statement reference", type: "text", required: true },
                          { name: "confirm", label: "I have checked the bank statement", type: "checkbox" }]} />
                        <EntityForm area="billing" path={`invoices/${i.id}/payments/${p.id}/reject`} method="POST" submitLabel="Reject" fields={reason} />
                      </div>
                    </details>
                  ) : null}
                  {!p.order_id && p.refundable_minor > 0 && can("refunds.request") ? (
                    <details className="mt-2"><summary className="type-label cursor-pointer text-primary">Request a refund</summary>
                      <div className="mt-3"><EntityForm area="billing" path={`invoices/${i.id}/refunds`} method="POST" submitLabel="Request refund" initial={{ amount_minor: p.refundable_minor, destination: "original_method" }} extra={{ payment_id: p.id }} fields={[
                        { name: "amount_minor", label: `Amount (up to ${m(p.refundable_minor)})`, type: "minor", required: true },
                        { name: "destination", label: "Refund to", type: "select", options: [{ value: "original_method", label: "The original payment method" }, { value: "wallet", label: "Account balance" }] },
                        { name: "reason", label: "Reason", type: "textarea", required: true }]} /></div>
                    </details>
                  ) : null}
                </li>
              ))}</ul>
            )}
            {i.refunds.length ? (
              <ul className="mt-4 flex flex-col gap-2">{i.refunds.map((r) => (
                <li key={r.id} className="type-body-sm flex flex-wrap items-center gap-2 rounded-lg bg-surface-sunken p-3">
                  <Status value={r.status} /><span className="tabular-nums">{m(r.amount_minor)}</span><span>to {r.destination.replace("_", " ")}</span><span className="text-ink-muted">· {r.reason} · requested by {r.requested_by}</span>
                  {r.status === "requested" && can("refunds.approve") ? <span className="ml-auto flex gap-2"><ActionButton area="billing" path={`invoices/${i.id}/refunds/${r.id}/decision`} body={{ decision: "approve" }} label="Approve" variant="secondary" confirm="Approve this refund? A second person must approve; you cannot approve your own request." /><ActionButton area="billing" path={`invoices/${i.id}/refunds/${r.id}/decision`} body={{ decision: "reject", note: "Rejected from the invoice page" }} label="Reject" /></span> : null}
                  {r.status === "approved" && r.destination === "original_method" && can("refunds.approve") ? <div className="w-full"><EntityForm area="billing" path={`invoices/${i.id}/refunds/${r.id}/sent`} method="POST" submitLabel="Mark as sent" fields={[{ name: "reference", label: "Refund reference at the provider or bank", type: "text", required: true }, { name: "confirm", label: "The money has been sent", type: "checkbox" }]} /></div> : null}
                </li>
              ))}</ul>
            ) : null}
          </Section>
          <Section title="Ledger" description="Posted entries are permanent. A void or credit adds new, linked entries.">
            <ul className="flex flex-col gap-3">{i.ledger.map((t) => (
              <li key={t.id} className="rounded-lg border border-line p-3">
                <p className="type-label text-ink">{t.type}{t.reverses ? <Badge tone="warning" className="ml-2">Reversal</Badge> : null}<span className="type-body-sm ml-2 font-normal text-ink-muted">{formatDateTime(t.at)} · {t.description}</span></p>
                <table className="type-body-sm mt-2 w-full"><caption className="sr-only">Entries</caption><thead><tr className="text-left text-ink-muted"><th scope="col" className="font-normal">Account</th><th scope="col" className="text-right font-normal">Debit</th><th scope="col" className="text-right font-normal">Credit</th></tr></thead>
                  <tbody>{t.entries.map((e, k) => <tr key={k}><td>{e.account}</td><td className="text-right tabular-nums">{e.debit_minor ? m(e.debit_minor) : ""}</td><td className="text-right tabular-nums">{e.credit_minor ? m(e.credit_minor) : ""}</td></tr>)}</tbody></table>
              </li>
            ))}</ul>
          </Section>
        </div>

        <div>
          {manage && i.status === "draft" ? (
            <Section title="Draft">
              <EntityForm area="billing" path={`invoices/${i.id}/issue`} method="POST" submitLabel="Issue and email" initial={{ due_days: 7 }} fields={[{ name: "due_days", label: "Due in (days)", type: "number", required: true }]} />
            </Section>
          ) : null}
          {manage && i.status !== "draft" && i.status !== "void" && !i.order_id ? (
            <Section title="Credit note" description="Reduces what the customer owes, or adds credit to their balance. Tax is credited in proportion.">
              <EntityForm area="billing" idempotent path={`invoices/${i.id}/credit-notes`} method="POST" submitLabel="Issue credit note" initial={{ applied_to: open ? "invoice_balance" : "wallet" }} fields={[
                { name: "amount_minor", label: `Amount incl. tax (${i.currency})`, type: "minor", required: true },
                { name: "applied_to", label: "Apply to", type: "select", options: [...(open ? [{ value: "invoice_balance", label: "This invoice’s balance" }] : []), { value: "wallet", label: "Customer’s account balance" }] },
                { name: "reason", label: "Reason (shown on the credit note)", type: "textarea", required: true }]} />
            </Section>
          ) : null}
          {manage && open ? (
            <Section title="More time" description="A later due date. Suspension waits until then.">
              <EntityForm area="billing" path={`invoices/${i.id}/extend`} method="POST" submitLabel="Extend" fields={[{ name: "due_at", label: "New due date", type: "date", required: true }, ...reason]} />
            </Section>
          ) : null}
          {manage && i.status !== "void" && i.status !== "draft" ? <Section title="Email"><ActionButton area="billing" path={`invoices/${i.id}/resend`} label="Email it again" variant="secondary" /></Section> : null}
          {manage && (i.status === "draft" || (open && i.paid_minor === 0 && i.credited_minor === 0 && !i.order_id)) ? (
            <Section title={i.status === "draft" ? "Discard draft" : "Void"} description={i.status === "draft" ? "Deletes the draft. Nothing was posted." : "Cancels the invoice with a reversing ledger entry. The number stays used."}>
              <EntityForm area="billing" path={`invoices/${i.id}/void`} method="POST" submitLabel={i.status === "draft" ? "Discard" : "Void invoice"} fields={reason} />
            </Section>
          ) : null}
          {i.credit_notes.length ? (
            <Section title="Credit notes">
              <ul className="type-body-sm flex flex-col gap-2">{i.credit_notes.map((c) => <li key={c.id}><span className="type-label">{c.number}</span> · {m(c.total_minor)} · {c.kind} → {c.applied_to.replace("_", " ")}<span className="block text-ink-muted">{formatDate(c.issued_at)} · {c.reason}</span></li>)}</ul>
            </Section>
          ) : null}
        </div>
      </div>
    </>
  );
}
