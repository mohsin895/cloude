import type { Metadata } from "next";
import Link from "next/link";
import { EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Denied, Status, Unavailable } from "@/components/portal/Bits";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { CYCLE_LABEL, money } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import { quoteDecisionAction } from "../portal-actions";

export const metadata: Metadata = { title: "Quotes" };

type Q = { id: string; number: string; status: string; product: string | null; plan: string | null; requirements: string; currency: string; created_at: string; responded_at: string | null;
  quote: { recurring_minor: number; setup_minor: number; cycle: string; terms: string | null; valid_until: string | null } | null };

export default async function QuotesPage() {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view")) return <><PageHeader title="Quotes" /><Denied what="quotes" /></>;
  const res = await portal<Q[]>(active.org.id, "quotes");
  if (!res.ok) return <><PageHeader title="Quotes" /><Unavailable detail={res.problem.detail} /></>;
  const canManage = Boolean(res.meta.can_manage);
  return (
    <>
      <PageHeader title="Quotes" description="Custom configurations and enterprise pricing you asked us for. Accepting a quote tells our team to set up the order at the quoted price."
        action={<Link href="/custom-servers" className="type-label inline-flex h-10 items-center rounded-md bg-primary px-4 text-primary-ink hover:opacity-90">Request a quote</Link>} />
      {res.data.length === 0 ? <EmptyState icon={<Icon name="document" />} title="No quote requests yet" description="Ask for a custom server, GPU cluster or enterprise pricing and the quote appears here." /> : (
        <ul className="flex flex-col gap-4">
          {res.data.map((q) => (
            <li key={q.id} className="rounded-xl border border-line bg-surface p-5">
              <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                <div><p className="type-label text-ink">{q.product ? `${q.product}${q.plan ? ` — ${q.plan}` : ""}` : "Custom configuration"}</p><p className="type-body-sm text-ink-muted">{q.number} · requested {formatDate(q.created_at)}</p></div>
                <Status value={q.status === "new" || q.status === "reviewing" ? "pending" : q.status === "quoted" ? "open" : q.status === "accepted" ? "active" : q.status === "declined" || q.status === "withdrawn" ? "cancelled" : q.status} />
              </div>
              <p className="type-body-sm mb-3 whitespace-pre-wrap text-ink-muted">{q.requirements.length > 400 ? `${q.requirements.slice(0, 400)}…` : q.requirements}</p>
              {q.quote ? (
                <div className="rounded-lg bg-surface-sunken p-4">
                  <p className="type-heading-sm tabular-nums text-ink">{money(q.quote.recurring_minor, q.currency)} <span className="type-body-sm text-ink-muted">/ {(CYCLE_LABEL[q.quote.cycle] ?? q.quote.cycle).toLowerCase()}</span></p>
                  {q.quote.setup_minor ? <p className="type-body-sm text-ink-muted">+ {money(q.quote.setup_minor, q.currency)} setup</p> : null}
                  {q.quote.terms ? <p className="type-body-sm mt-2 whitespace-pre-wrap text-ink">{q.quote.terms}</p> : null}
                  <p className="type-body-sm mt-2 text-ink-muted">Valid until {formatDate(q.quote.valid_until)}{q.responded_at ? ` · answered ${formatDateTime(q.responded_at)}` : ""}</p>
                  {q.status === "quoted" && canManage ? (
                    <div className="mt-3 flex gap-2">
                      <form action={quoteDecisionAction}><input type="hidden" name="quote" value={q.id} /><input type="hidden" name="decision" value="accept" /><button className="type-label h-9 rounded-md bg-primary px-4 text-primary-ink">Accept quote</button></form>
                      <form action={quoteDecisionAction}><input type="hidden" name="quote" value={q.id} /><input type="hidden" name="decision" value="decline" /><button className="type-label h-9 rounded-md border border-line px-4 text-ink">Decline</button></form>
                    </div>
                  ) : null}
                </div>
              ) : q.status === "new" || q.status === "reviewing" ? (
                <div className="flex items-center justify-between gap-3"><p className="type-body-sm text-ink-muted">Our team is preparing your quote.</p>
                  {canManage ? <form action={quoteDecisionAction}><input type="hidden" name="quote" value={q.id} /><input type="hidden" name="decision" value="withdraw" /><button className="type-label rounded-sm px-2 py-1 text-ink-muted hover:text-ink">Withdraw request</button></form> : null}</div>
              ) : null}
            </li>
          ))}
        </ul>
      )}
    </>
  );
}
