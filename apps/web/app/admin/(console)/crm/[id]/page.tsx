import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge } from "@nelsis/ui";
import { EntityForm } from "@/components/admin/EntityForm";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { amt, num } from "@/lib/mgmt/format";

export const metadata: Metadata = { title: "Customer" };
export const dynamic = "force-dynamic";

type Money = { currency: string; n?: number; open?: string; amount?: string; balance?: string; status?: string };
type Detail = {
  organization: { id: string; name: string; legal_name: string | null; status: string; kyc_status: string; country_code: string | null; default_currency: string; tax_id: string | null; billing_email: string | null; timezone: string | null; credit_limit: string | null; tags: string[]; parent_id: string | null; created_at: string };
  parent: { id: string; name: string } | null; children: { id: string; name: string; status: string }[];
  members: { id: string; name: string; email: string; role: string | null; last_login_at: string | null; status: string }[];
  figures: { mrr_by_currency: Record<string, string>; live_services: number; open_invoices: Money[]; wallets: Money[]; orders: number; open_tickets: number; lifetime_paid: Money[] };
  group: { organizations: number; live_services: number; open_invoices: Money[] };
  enterprise: { tier: string; status: string; account_manager_id: string | null; contract_start: string | null; contract_end: string | null; committed_monthly: string | null; currency: string | null; payment_terms_days: number | null; notes: string | null } | null;
  reseller: { id: string; tier: string; status: string; discount_percent: string } | null; reseller_parent: { id: string; name: string } | null;
  notes: { id: string; body: string; pinned: boolean; created_at: string; author: string | null }[];
  history: { id: string; event: string; actor_type: string; created_at: string; new_values: string | null }[];
};

export default async function Customer({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  if (!/^[0-9a-z]{26}$/.test(id)) notFound();
  const me = await requireStaff("customers.view");
  const r = await backend<Detail>(`/staff/mgmt/customers/${id}`, { auth: "staff" });
  if (!r.ok) return r.problem.status === 404 ? notFound() : <Unavailable detail={r.problem.detail} />;
  const d = r.data, o = d.organization, f = d.figures;
  const manage = me.permissions.includes("customers.manage");
  return (
    <>
      <PageHeader title={o.name} description={<span className="flex flex-wrap items-center gap-2"><Status value={o.status} /><span>KYC: {o.kyc_status}</span>{d.enterprise ? <Badge tone="primary">Enterprise · {d.enterprise.tier}</Badge> : null}{d.reseller ? <Badge tone="info">Reseller · {d.reseller.tier}</Badge> : null}{o.tags.map((t) => <Badge key={t} tone="outline">{t}</Badge>)}</span>}
        action={<span className="flex gap-3"><Link className="type-label text-primary hover:underline" href={`/admin/quotations/new?org=${o.id}`}>New quotation</Link><Link className="type-label text-primary hover:underline" href={`/admin/billing/wallets/${o.id}`}>Wallet</Link></span>} />
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {[
          ["Monthly recurring", Object.keys(f.mrr_by_currency).length ? Object.entries(f.mrr_by_currency).map(([c, v]) => amt(v, c)).join(" · ") : "—"],
          ["Live services", num(f.live_services)], ["Orders", num(f.orders)], ["Open tickets", num(f.open_tickets)],
          ["Open invoices", f.open_invoices.length ? f.open_invoices.map((i) => `${amt(i.open, i.currency)} (${i.n})`).join(" · ") : "None"],
          ["Lifetime paid", f.lifetime_paid.length ? f.lifetime_paid.map((i) => amt(i.amount, i.currency)).join(" · ") : "—"],
          ["Wallet", f.wallets.length ? f.wallets.map((w) => amt(w.balance, w.currency)).join(" · ") : "—"], ["Customer since", formatDate(o.created_at)],
        ].map(([k, v]) => <div key={k} className="rounded-lg border border-line bg-surface p-4"><p className="type-body-sm text-ink-muted">{k}</p><p className="type-label mt-1 break-words text-ink tabular-nums">{v}</p></div>)}
      </div>

      <div className="mt-8 grid gap-8 xl:grid-cols-2">
        <Section title="Account">
          <dl className="type-body-sm grid gap-x-4 gap-y-2 sm:grid-cols-[10rem_1fr]">
            {[["Legal name", o.legal_name], ["Billing email", o.billing_email], ["Tax ID", o.tax_id], ["Country", o.country_code], ["Currency", o.default_currency], ["Time zone", o.timezone], ["Credit limit", o.credit_limit]].map(([k, v]) => <div key={k} className="contents"><dt className="text-ink-muted">{k}</dt><dd>{v || "—"}</dd></div>)}
          </dl>
        </Section>
        <Section title="Company group" description="One level: a parent and its subsidiaries. Grouping is for reporting and account management; each company is still invoiced separately.">
          {d.parent ? <p className="type-body-sm mb-2">Part of <Link className="text-primary hover:underline" href={`/admin/crm/${d.parent.id}`}>{d.parent.name}</Link></p> : null}
          {d.reseller_parent ? <p className="type-body-sm mb-2">Customer of reseller <Link className="text-primary hover:underline" href={`/admin/resellers/${d.reseller_parent.id}`}>{d.reseller_parent.name}</Link></p> : null}
          {d.children.length ? (
            <>
              <p className="type-body-sm mb-2 text-ink-muted">{d.group.organizations} companies in the group · {d.group.live_services} live services{d.group.open_invoices.length ? ` · open ${d.group.open_invoices.map((i) => amt(i.open, i.currency)).join(", ")}` : ""}</p>
              <ul className="type-body-sm divide-y divide-line rounded-md border border-line">{d.children.map((c) => <li key={c.id} className="flex items-center justify-between px-3 py-2"><Link className="text-primary hover:underline" href={`/admin/crm/${c.id}`}>{c.name}</Link><Status value={c.status} /></li>)}</ul>
            </>
          ) : !d.parent ? <p className="type-body-sm text-ink-muted">Not part of a group.</p> : null}
        </Section>
      </div>

      {manage ? (
        <div className="grid gap-8 xl:grid-cols-2">
          <Section title="Status, tags and group" description="Suspending an organisation blocks its sign-ins to billing actions per the platform rules; closing is final for new orders.">
            <EntityForm area="mgmt" path={`customers/${o.id}`} method="PATCH" initial={{ status: o.status, tags: o.tags, parent_id: o.parent_id }} fields={[
              { name: "status", label: "Status", type: "select", options: ["active", "suspended", "closed"].map((v) => ({ value: v, label: v })), width: "half" },
              { name: "parent_id", label: "Parent company ID", type: "text", hint: "Leave empty for none. Cycles and deeper levels are refused.", width: "half" },
              { name: "tags", label: "Tags", type: "list", hint: "Letters, numbers, spaces, - and _", placeholder: "vip" },
            ]} />
          </Section>
          <Section title="Enterprise account" description="Tier, commitment and renewal tracking.">
            <EntityForm area="mgmt" path={`customers/${o.id}/enterprise`} method="PUT" submitLabel={d.enterprise ? "Save" : "Create enterprise account"} initial={d.enterprise ?? { tier: "enterprise", status: "prospect" }}
              danger={d.enterprise ? { label: "Remove enterprise record", path: `customers/${o.id}/enterprise`, confirm: "Remove the enterprise record? The customer and its services are not affected." } : undefined}
              fields={[
                { name: "tier", label: "Tier", type: "select", options: ["enterprise", "strategic", "public-sector"].map((v) => ({ value: v, label: v })), width: "third" },
                { name: "status", label: "Status", type: "select", options: ["prospect", "active", "churned"].map((v) => ({ value: v, label: v })), width: "third" },
                { name: "payment_terms_days", label: "Payment terms (days)", type: "number", width: "third" },
                { name: "contract_start", label: "Contract start", type: "date", width: "half" }, { name: "contract_end", label: "Contract end", type: "date", width: "half" },
                { name: "committed_monthly", label: "Committed per month", type: "money", width: "half" },
                { name: "currency", label: "Currency", type: "select", empty: "—", options: ["BDT", "USD"].map((v) => ({ value: v, label: v })), width: "half" },
                { name: "account_manager_id", label: "Account manager (staff ID)", type: "text", width: "full" },
                { name: "notes", label: "Notes", type: "textarea", width: "full" },
              ]} />
          </Section>
        </div>
      ) : null}

      <Section title="Notes" description="Internal only. The customer never sees these.">
        {manage ? <div className="mb-5 max-w-2xl"><EntityForm area="mgmt" path={`customers/${o.id}/notes`} method="POST" resetOnSave submitLabel="Add note" fields={[{ name: "body", label: "Note", type: "textarea", required: true }, { name: "pinned", label: "Pin to the top", type: "checkbox" }]} /></div> : null}
        {d.notes.length ? <ul className="flex flex-col gap-3">{d.notes.map((n) => <li key={n.id} className="rounded-md border border-line p-3"><p className="type-body-sm whitespace-pre-wrap text-ink">{n.body}</p><p className="type-body-sm mt-1 text-ink-subtle">{n.pinned ? "Pinned · " : ""}{n.author ?? "System"} · {formatDateTime(n.created_at)}</p></li>)}</ul> : <p className="type-body-sm text-ink-muted">No notes yet.</p>}
      </Section>

      <div className="grid gap-8 xl:grid-cols-2">
        <Section title="People">
          <Table caption="Members" head={["Name", "Role", "Last sign-in", "Status"]} empty={d.members.length ? undefined : "No members."}>
            {d.members.map((m) => <tr key={m.id}><td>{m.name}<span className="type-body-sm block text-ink-muted">{m.email}</span></td><td>{m.role ?? "—"}</td><td className="whitespace-nowrap">{formatDateTime(m.last_login_at)}</td><td><Status value={m.status} /></td></tr>)}
          </Table>
        </Section>
        <Section title="Change history" description="From the audit log.">
          <Table caption="Change history" head={["When", "Event", "By"]} empty={d.history.length ? undefined : "No recorded changes."}>
            {d.history.map((h) => <tr key={h.id}><td className="whitespace-nowrap">{formatDateTime(h.created_at)}</td><td>{h.event}</td><td>{h.actor_type}</td></tr>)}
          </Table>
        </Section>
      </div>
    </>
  );
}
