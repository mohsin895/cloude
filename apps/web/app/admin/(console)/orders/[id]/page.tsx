import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { ConfirmTransferForm, RefundRequestForm } from "@/components/admin/OrderForms";
import { Back, KeyValues } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { money } from "@/lib/portal/format";
import { ORDER_STATUS_TONE, PERIOD_LABEL, type OrderDetail } from "@/lib/api/orders";

export const metadata: Metadata = { title: "Order" };
export const dynamic = "force-dynamic";

const reason: FieldDef[] = [{ name: "reason", label: "Reason", type: "textarea", required: true }];

export default async function AdminOrderPage({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("orders.view");
  const can = (p: string) => me.permissions.includes(p);
  const { id } = await params;
  const res = await backend<OrderDetail>(`/staff/orders/${encodeURIComponent(id)}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const o = res.data;
  const t = o.transitions ?? [];

  return (
    <>
      <Back href="/admin/orders" label="Orders" />
      <PageHeader title={`Order ${o.number}`} description={`${o.organization?.name ?? ""} · placed ${formatDateTime(o.placed_at)} by ${o.placed_by?.name ?? "—"} (${o.placed_by?.email ?? ""})`}
        action={<span className="flex gap-2"><Badge tone={ORDER_STATUS_TONE[o.status] ?? "neutral"} dot data-testid="admin-order-status">{o.status_label}</Badge>{o.hold ? <Badge tone="warning">On hold</Badge> : null}</span>} />

      {o.hold ? <div className="mb-6 rounded-xl border border-warning bg-warning-soft p-4"><p className="type-label text-ink">On hold since {formatDateTime(o.hold.at)}</p><p className="type-body-sm text-ink">{o.hold.reason}</p>
        {can("orders.manage") ? <div className="mt-3"><EntityForm area="orders" path={`${o.id}/release`} method="POST" submitLabel="Release hold" fields={[{ name: "note", label: "Note", type: "text" }]} /></div> : null}</div> : null}

      <div className="grid gap-6 xl:grid-cols-[1fr_380px]">
        <div className="flex flex-col gap-6">
          <Section title="Items and provisioning">
            <ul className="flex flex-col gap-4">
              {o.items.map((i) => (
                <li key={i.id} className="rounded-xl border border-line bg-surface p-4" data-testid="admin-order-item">
                  <div className="flex flex-wrap justify-between gap-3">
                    <div><p className="type-label text-ink">{i.description}</p>
                      <p className="type-body-sm text-ink-muted">{[i.cycle ? `every ${PERIOD_LABEL[i.cycle] ?? i.cycle}` : i.years ? `${i.years} yr` : null, i.location, `qty ${i.quantity}`, `renews ${money(i.renewal_minor, o.currency)}`].filter(Boolean).join(" · ")}</p>
                      {i.failure_reason ? <p className="type-body-sm text-danger">{i.failure_reason}</p> : null}</div>
                    <div className="text-right"><p className="type-body-md tabular-nums">{money(i.total_minor, o.currency)}</p><Badge tone={i.status === "active" ? "success" : i.status === "failed" ? "danger" : "neutral"}>{i.status}</Badge></div>
                  </div>
                  {i.services.length ? (
                    <ul className="type-body-sm mt-3 space-y-1 border-t border-line pt-3">
                      {i.services.map((s) => <li key={s.id} className="flex flex-wrap gap-2"><span className="text-ink">#{s.instance} {s.label}</span><span className="text-ink-muted">{s.status}{s.provider_ref ? ` · ref ${s.provider_ref}` : ""}</span>
                        {(s.jobs ?? []).map((j) => <span key={j.id} className="text-ink-muted">· job {j.action} {j.status}{j.manual && j.status === "queued" ? " (manual)" : ""}{j.error ? ` — ${j.error}` : ""}</span>)}</li>)}
                    </ul>
                  ) : null}
                  {can("services.manage") && (i.status === "provisioning" || i.status === "failed") ? (
                    <details className="mt-3"><summary className="type-label cursor-pointer text-primary">Complete provisioning</summary>
                      <div className="mt-3"><EntityForm area="orders" path={`${o.id}/items/${i.id}/complete`} method="POST" submitLabel="Mark as set up" fields={[
                        ...(i.kind === "service" ? [{ name: "provider_ref", label: "Provider reference (VM id, account)", type: "text", width: "half" } as FieldDef, { name: "label", label: "Label", type: "text", width: "half" } as FieldDef]
                          : [{ name: "registrar_ref", label: "Registrar reference", type: "text", width: "half" } as FieldDef, { name: "expires_at", label: "Expires on", type: "date", width: "half" } as FieldDef]),
                        { name: "note", label: "Internal note", type: "textarea" },
                        { name: "confirm", label: "The service is set up and working at the provider", type: "checkbox" },
                      ]} /></div>
                    </details>
                  ) : null}
                  {can("services.manage") && i.status === "provisioning" ? <details className="mt-2"><summary className="type-label cursor-pointer text-danger">Mark as failed</summary><div className="mt-3"><EntityForm area="orders" path={`${o.id}/items/${i.id}/fail`} method="POST" submitLabel="Mark failed" fields={reason} /></div></details> : null}
                  {can("services.manage") && i.status === "failed" ? <div className="mt-2"><ActionButton area="orders" path={`${o.id}/items/${i.id}/retry`} label="Retry provisioning" variant="secondary" /></div> : null}
                </li>
              ))}
            </ul>
          </Section>

          <Section title="Payments">
            {o.payments.length === 0 ? <p className="type-body-sm text-ink-muted">No payment attempts yet.</p> : (
              <ul className="flex flex-col gap-3">
                {o.payments.map((p) => (
                  <li key={p.id} className={`rounded-xl border p-4 ${p.needs_review ? "border-warning" : "border-line"} bg-surface`} data-testid="admin-payment">
                    <div className="flex flex-wrap justify-between gap-2">
                      <div><p className="type-label text-ink">#{p.attempt} {p.gateway} · {p.reference}</p>
                        <p className="type-body-sm text-ink-muted">{formatDateTime(p.created_at)}{p.verified_at ? ` · verified ${formatDateTime(p.verified_at)} by ${p.verification_method}` : ""}{p.gateway_txn_id ? ` · txn ${p.gateway_txn_id}` : ""}</p>
                        {p.customer_reference ? <p className="type-body-sm text-ink">Customer reported transfer: <strong>{p.customer_reference}</strong> ({formatDateTime(p.reported_at)})</p> : null}
                        {p.failure_reason && p.status !== "succeeded" ? <p className="type-body-sm text-ink-muted">{p.failure_reason}</p> : null}
                        {p.needs_review ? <p className="type-body-sm text-warning">Review: {p.review_reason}</p> : null}</div>
                      <div className="text-right"><p className="tabular-nums">{money(p.amount_minor, p.currency)}</p><Badge tone={p.status === "succeeded" ? "success" : p.status === "failed" ? "danger" : "neutral"}>{p.status}</Badge></div>
                    </div>
                    {can("payments.verify") && p.method === "bank_transfer" && (p.status === "pending" || p.status === "initiated") ? (
                      <>
                        <ConfirmTransferForm order={o.id} payment={p.id} expectedMinor={p.amount_minor} currency={p.currency} />
                        <details className="mt-2"><summary className="type-label cursor-pointer text-danger">Reject this transfer</summary><div className="mt-2"><EntityForm area="orders" path={`${o.id}/payments/${p.id}/reject`} method="POST" submitLabel="Reject" fields={reason} /></div></details>
                      </>
                    ) : null}
                    {can("payments.verify") && p.needs_review ? <details className="mt-2"><summary className="type-label cursor-pointer text-primary">Clear review flag</summary><div className="mt-2"><EntityForm area="orders" path={`${o.id}/payments/${p.id}/review`} method="POST" submitLabel="Clear" fields={[{ name: "note", label: "What you checked", type: "textarea", required: true }]} /></div></details> : null}
                    {can("refunds.request") && (p.refundable_minor ?? 0) > 0 ? <details className="mt-2"><summary className="type-label cursor-pointer text-primary">Refund…</summary><RefundRequestForm order={o.id} payment={p.id} refundableMinor={p.refundable_minor ?? 0} currency={p.currency} /></details> : null}
                  </li>
                ))}
              </ul>
            )}
          </Section>

          {(o.refunds ?? []).length ? (
            <Section title="Refunds">
              <ul className="flex flex-col gap-3">
                {(o.refunds ?? []).map((r) => (
                  <li key={r.id} className="rounded-xl border border-line bg-surface p-4">
                    <div className="flex flex-wrap justify-between gap-2"><div><p className="type-label text-ink">{money(r.amount_minor, o.currency)} to {r.destination === "wallet" ? "account balance" : "original method"}</p>
                      <p className="type-body-sm text-ink-muted">{r.reason} · requested by {r.requested_by} {formatDateTime(r.created_at)}{r.approved_by ? ` · approved by ${r.approved_by}` : ""}{r.gateway_ref ? ` · ref ${r.gateway_ref}` : ""}</p>
                      {r.decision_note ? <p className="type-body-sm text-ink-muted">Note: {r.decision_note}</p> : null}</div><Badge tone={r.status === "succeeded" ? "success" : r.status === "rejected" ? "danger" : "warning"}>{r.status}</Badge></div>
                    {can("refunds.approve") && r.status === "requested" ? <div className="mt-3"><EntityForm area="orders" path={`${o.id}/refunds/${r.id}/decision`} method="POST" submitLabel="Record decision" fields={[
                      { name: "decision", label: "Decision", type: "select", required: true, options: [{ value: "approve", label: "Approve" }, { value: "reject", label: "Reject" }] }, { name: "note", label: "Note (required to reject)", type: "text" }]} /></div> : null}
                    {can("refunds.approve") && r.status === "approved" && r.destination === "original_method" ? <div className="mt-3"><EntityForm area="orders" path={`${o.id}/refunds/${r.id}/sent`} method="POST" submitLabel="Mark as sent" fields={[
                      { name: "reference", label: "Provider or bank refund reference", type: "text", required: true }, { name: "confirm", label: "The money has been sent to the customer", type: "checkbox" }]} /></div> : null}
                  </li>
                ))}
              </ul>
            </Section>
          ) : null}

          <Section title="History">
            <ol className="flex flex-col gap-2">
              {[...o.timeline].reverse().map((e, n) => (
                <li key={n} className="type-body-sm flex gap-3"><span className="w-40 shrink-0 text-ink-muted">{formatDateTime(e.at)}</span>
                  <span className="text-ink">{e.internal ? <Badge tone="neutral" className="mr-2">internal</Badge> : null}{e.message}{e.detail ? <span className="text-ink-muted"> — {e.detail}</span> : null}{e.actor ? <span className="text-ink-subtle"> ({e.actor === "staff_users" ? "staff" : e.actor === "users" ? "customer" : e.actor})</span> : null}</span></li>
              ))}
            </ol>
          </Section>
        </div>

        <aside className="flex flex-col gap-6">
          <Section title="Summary">
            <KeyValues items={[
              ["Total", money(o.total_minor, o.currency)], ["Tax", money(o.tax_minor, o.currency)], ["Discount", o.discount_minor ? `${money(o.discount_minor, o.currency)}${o.coupon_code ? ` (${o.coupon_code})` : ""}` : "—"],
              ["Renews at", money(o.renewal_total_minor, o.currency)], ["Payment due", formatDateTime(o.payment_due_at)], ["Paid", formatDateTime(o.paid_at)],
              ["Invoice", o.invoice ? `${o.invoice.number} (${o.invoice.status})` : "—"],
              ["Organisation", o.organization ? `${o.organization.name} (${o.organization.status})` : "—"],
              ["Contact", `${o.contact.name ?? ""} · ${o.contact.email ?? ""}${o.contact.phone ? ` · ${o.contact.phone}` : ""}`],
              ["Company", o.company ? `${o.company.name ?? ""}${o.company.tax_id ? ` · ${o.company.tax_id}` : ""}` : "—"],
              ["Billing address", [o.billing_address.line1, o.billing_address.line2, o.billing_address.city, o.billing_address.postal_code, o.billing_address.country].filter(Boolean).join(", ")],
              ["Terms", `v${o.terms.version} accepted ${formatDateTime(o.terms.accepted_at)}`], ["IP", o.ip ?? "—"],
            ]} />
          </Section>
          {can("orders.manage") ? (
            <Section title="Intervene">
              <div className="flex flex-col gap-4">
                {!o.hold && !["active", "cancelled", "refunded"].includes(o.status) ? <details><summary className="type-label cursor-pointer text-primary">Put on hold</summary><div className="mt-2"><EntityForm area="orders" path={`${o.id}/hold`} method="POST" submitLabel="Hold order" fields={reason} /></div></details> : null}
                {t.includes("cancelled") ? <details><summary className="type-label cursor-pointer text-danger">Cancel order</summary><p className="type-caption my-2 text-ink-muted">Voids the invoice and releases capacity and the promotion. Paid orders must be refunded instead.</p><EntityForm area="orders" path={`${o.id}/cancel`} method="POST" submitLabel="Cancel order" fields={reason} /></details> : null}
                <details open><summary className="type-label cursor-pointer text-primary">Add a note</summary><div className="mt-2"><EntityForm area="orders" path={`${o.id}/notes`} method="POST" submitLabel="Add note" resetOnSave fields={[
                  { name: "text", label: "Note", type: "textarea", required: true }, { name: "customer_visible", label: "Show this note to the customer", type: "checkbox" }]} /></div></details>
              </div>
            </Section>
          ) : null}
        </aside>
      </div>
    </>
  );
}
