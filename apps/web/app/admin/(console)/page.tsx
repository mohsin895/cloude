import type { Metadata } from "next";
import Link from "next/link";
import { Badge, Icon, StatCard } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { RevenueChart } from "@/components/mgmt/RevenueChart";
import { Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { amt, change, hours, num, pct } from "@/lib/mgmt/format";
import type { Dashboard } from "@/lib/mgmt/types";

export const metadata: Metadata = { title: "Overview" };
export const dynamic = "force-dynamic";

const PERIODS = [7, 30, 90, 365];

export default async function AdminHome({ searchParams }: { searchParams: Promise<{ denied?: string; days?: string }> }) {
  const me = await requireStaff();
  const { denied, days } = await searchParams;
  const period = PERIODS.includes(Number(days)) ? Number(days) : 30;
  const denial = denied ? <Notice tone="warning" className="mb-6">Your roles don’t include the “{denied}” permission.</Notice> : null;

  if (!me.permissions.includes("analytics.view")) {
    return (
      <>
        <PageHeader title={`Hello, ${me.name.split(" ")[0]}`} description="Business figures are shown to roles with the analytics permission. Use the menu for the areas you can work in." action={<Link href="/admin/modules" className="type-label text-primary hover:underline">All modules</Link>} />
        {denial}
        <Section title="Your access">
          <p className="type-body-sm mb-3 text-ink-muted">Roles: {me.roles.join(", ")}</p>
          <div className="flex flex-wrap gap-1.5" data-testid="permissions">{me.permissions.map((p) => <Badge key={p} tone="outline">{p}</Badge>)}</div>
        </Section>
      </>
    );
  }

  const res = await backend<Dashboard>(`/staff/mgmt/dashboard?days=${period}`, { auth: "staff" });
  if (!res.ok) {
    return <><PageHeader title="Overview" />{denial}<Notice tone="danger">The dashboard could not be loaded: {res.problem.detail}</Notice></>;
  }
  const d = res.data;
  const cur = d.reporting_currency;
  const thisM = d.revenue.this_month, lastM = d.revenue.last_month;
  const churnRate = d.churn.rate_percent;
  const hotCount = d.utilization.hot_servers.length + d.utilization.hosting_over_warn + d.utilization.pools_over_warn;

  return (
    <>
      <PageHeader
        title={`Hello, ${me.name.split(" ")[0]}`}
        description={<>Business overview, computed live from the database · reporting currency {cur} · updated {formatDateTime(d.generated_at)}</>}
        action={<Link href="/admin/reports" className="type-label text-primary hover:underline">Reports and exports</Link>}
      />
      {denial}
      <nav aria-label="Period" className="mb-5 flex flex-wrap items-center gap-2">
        <span className="type-body-sm text-ink-muted">Period for flow figures:</span>
        {PERIODS.map((p) => <Link key={p} href={p === 30 ? "/admin" : `/admin?days=${p}`} aria-current={p === period ? "true" : undefined} className={`type-label rounded-md border px-3 py-1 ${p === period ? "border-primary bg-primary-soft text-primary-soft-ink" : "border-line text-ink-muted hover:text-ink"}`}>{p === 365 ? "1 year" : `${p} days`}</Link>)}
      </nav>
      {d.unconverted_currencies.length || d.outstanding.unconverted.length ? <Notice tone="warning" className="mb-5">No exchange rate is set for {[...new Set([...d.unconverted_currencies, ...d.outstanding.unconverted])].join(", ")}, so those amounts are left out of the {cur} totals below. Set rates under Finance → Currencies.</Notice> : null}

      <section aria-label="Key figures" className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Total customers" value={num(d.customers.total)} hint={`${num(d.customers.new_in_period)} new · ${num(d.customers.with_live_service)} with a live service`} icon={<Icon name="team" />} />
        <StatCard label="Active subscriptions" value={num(d.subscriptions.active)} hint={`${num(d.subscriptions.new_in_period)} started in period`} icon={<Icon name="layers" />} />
        <StatCard label="Monthly recurring revenue" value={amt(d.mrr.reporting, cur)} hint={Object.keys(d.mrr.by_currency).length > 1 ? `Across ${Object.keys(d.mrr.by_currency).join(", ")}, converted` : "Excludes hourly servers"} icon={<Icon name="receipt" />} />
        <StatCard label="Annual recurring revenue" value={amt(d.arr.reporting, cur)} hint="MRR × 12" icon={<Icon name="receipt" />} />
        <StatCard label="Revenue this month" value={amt(thisM?.revenue_reporting, cur)} delta={change(thisM?.revenue_reporting, lastM?.revenue_reporting)} hint={lastM ? `vs ${amt(lastM.revenue_reporting, cur)} last month` : "No earlier month"} icon={<Icon name="payment" />} />
        <StatCard label="Outstanding invoices" value={amt(d.outstanding.reporting, cur)} hint={`${num(d.outstanding.count)} open · ${num(d.outstanding.overdue_count)} overdue`} icon={<Icon name="document" />} />
        <StatCard label="Payment success rate" value={pct(d.payments.success_rate_percent)} hint={d.payments.decided ? `${num(d.payments.succeeded)} paid · ${num(d.payments.failed)} failed in period` : "No decided payments in period"} icon={<Icon name="check" />} />
        <StatCard label="Customer churn" value={pct(churnRate, 2)} hint={d.churn.active_at_start ? `${num(d.churn.cancelled)} of ${num(d.churn.active_at_start)} cancelled in ${d.churn.window_days} days` : "No subscriptions at window start"} icon={<Icon name="transfer" />} />
        <StatCard label="Failed orders" value={num(d.failed_orders.in_period)} hint={`${num(d.failed_orders.open_now)} failed now · ${num(d.failed_orders.placed_in_period)} placed in period`} icon={<Icon name="alert" />} />
        <StatCard label="Provisioning failures" value={num(d.provisioning.failures_in_period)} hint={`${num(d.provisioning.dead_now)} given up · ${num(d.provisioning.awaiting_manual)} awaiting manual set-up`} icon={<Icon name="wrench" />} />
        <StatCard label="Server utilization" value={d.utilization.avg_cpu_percent === null ? "No data" : `${pct(d.utilization.avg_cpu_percent)} CPU`} hint={d.utilization.servers_reporting ? `${d.utilization.servers_reporting} of ${d.utilization.servers_active} servers reporting · ${hotCount} over ${d.utilization.warn_percent}%` : `${d.utilization.servers_active} active servers, none reporting`} icon={<Icon name="cpu" />} />
        <StatCard label="Domain renewals" value={num(d.domain_renewals.upcoming)} hint={`Next ${d.domain_renewals.window_days} days · ${num(d.domain_renewals.upcoming_without_auto_renew)} without auto-renew`} icon={<Icon name="domain" />} />
        <StatCard label="Support: first response" value={hours(d.support.median_first_response_hours)} hint={`${num(d.support.backlog)} open · SLA met ${pct(d.support.first_response_sla_rate_percent)} · CSAT ${d.support.csat_average ?? "—"}`} icon={<Icon name="support" />} />
        <StatCard label="Marketing conversions" value={pct(d.marketing.conversion_rate_percent)} hint={`${num(d.marketing.converted_customers)} of ${num(d.marketing.attributed_customers)} attributed customers ordered`} icon={<Icon name="activity" />} />
        <StatCard label="Leads" value={num(d.marketing.leads.total)} hint={`${num(d.marketing.leads.won)} won · win rate ${pct(d.marketing.leads.win_rate_percent)}`} icon={<Icon name="team" />} />
        <StatCard label="Pending KYC" value={num(d.customers.pending_kyc)} hint={`${num(d.customers.users)} users in total`} icon={<Icon name="security" />} />
      </section>

      <div className="mt-8 grid gap-8 xl:grid-cols-[1.4fr_1fr]">
        <Section title="Revenue"><RevenueChart series={d.revenue.series} currency={cur} /></Section>
        <Section title="Needs attention" description="Counts that call for action now.">
          <ul className="type-body-sm flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
            {[
              [d.outstanding.overdue_count, "overdue invoices", "/admin/billing/invoices?status=overdue", "billing.view"],
              [d.provisioning.awaiting_manual, "services awaiting manual set-up", "/admin/provisioning", "services.view"],
              [d.provisioning.dead_now, "provisioning jobs given up", "/admin/provisioning?mode=failed", "services.view"],
              [d.failed_orders.open_now, "failed orders", "/admin/orders?status=failed", "orders.view"],
              [d.customers.pending_kyc, "customers awaiting KYC", "/admin/crm?kyc=pending", "customers.view"],
              [d.support.backlog, "open support tickets", "/admin/support", "support.view"],
              [d.domain_renewals.upcoming_without_auto_renew, "domains expiring without auto-renew", "/admin/domains", "services.view"],
            ].map(([n, label, href, perm]) => (
              <li key={String(label)} className="flex items-center justify-between gap-3 px-4 py-3">
                <span><span className={`tabular-nums font-medium ${Number(n) > 0 ? "text-ink" : "text-ink-subtle"}`}>{num(Number(n))}</span> {label}</span>
                {me.permissions.includes(String(perm)) ? <Link href={String(href)} className="type-label text-primary hover:underline">Open</Link> : null}
              </li>
            ))}
          </ul>
        </Section>
      </div>

      <div className="mt-8 grid gap-8 xl:grid-cols-2">
        <Section title="Product performance" description={d.products.note}>
          <Table caption="Product performance" head={["Product", "Live services", "MRR", `Sold (${period} d)`]} empty={d.products.rows.length ? undefined : "No products yet."}>
            {d.products.rows.map((p) => (
              <tr key={p.id}><td>{p.name}<span className="type-body-sm ml-2 text-ink-subtle">{p.kind}</span></td><td className="tabular-nums">{num(p.live_services)}</td>
                <td className="tabular-nums">{Object.keys(p.mrr_by_currency).length ? Object.entries(p.mrr_by_currency).map(([c, v]) => <div key={c}>{amt(v, c)}</div>) : "—"}</td><td className="tabular-nums">{num(p.sold_in_period)}</td></tr>
            ))}
          </Table>
        </Section>
        <Section title="Capacity and utilization" description={`Highlighted at ${d.utilization.warn_percent}% and above (a setting).`}>
          <Table caption="Capacity" head={["Resource", "Use", "Status"]} empty={d.utilization.hot_servers.length + d.utilization.hosting_servers.length + d.utilization.capacity_pools.length ? undefined : "No servers, hosting panels or capacity pools report yet."}>
            {d.utilization.hot_servers.map((s) => <tr key={s.id}><td>{s.hostname}</td><td className="tabular-nums">CPU {pct(s.cpu_percent)}{s.memory_percent !== null ? ` · RAM ${pct(s.memory_percent)}` : ""}</td><td><Badge tone="danger" dot>Hot</Badge></td></tr>)}
            {d.utilization.hosting_servers.map((h) => <tr key={h.id}><td>{h.name} <span className="text-ink-subtle">(hosting panel)</span></td><td className="tabular-nums">{h.accounts} / {h.max_accounts} accounts · {pct(h.percent)}</td><td>{h.percent !== null && h.percent >= d.utilization.warn_percent ? <Badge tone="warning" dot>High</Badge> : <Badge tone="success" dot>OK</Badge>}</td></tr>)}
            {d.utilization.capacity_pools.map((p) => <tr key={p.id}><td>{p.label} <span className="text-ink-subtle">({p.resource})</span></td><td className="tabular-nums">{pct(p.percent)} reserved</td><td>{p.percent >= d.utilization.warn_percent ? <Badge tone="warning" dot>High</Badge> : <Badge tone="success" dot>OK</Badge>}</td></tr>)}
          </Table>
        </Section>
        <Section title="Recent provisioning failures">
          <Table caption="Provisioning failures" head={["Service", "Customer", "Action", "When", "State"]} empty={d.provisioning.recent.length ? undefined : "No failed provisioning jobs."}>
            {d.provisioning.recent.map((j) => <tr key={j.id}><td>{j.label}</td><td>{j.organization}</td><td>{j.action}</td><td className="whitespace-nowrap">{formatDateTime(j.updated_at)}</td><td><Status value={j.status} /></td></tr>)}
          </Table>
        </Section>
        <Section title="Failed orders">
          <Table caption="Failed orders" head={["Order", "Customer", "Total", "When"]} empty={d.failed_orders.recent.length ? undefined : "No failed orders."}>
            {d.failed_orders.recent.map((o) => <tr key={o.id}><td><Link className="type-label text-primary hover:underline" href={`/admin/orders/${o.id}`}>{o.number}</Link></td><td>{o.organization}</td><td className="whitespace-nowrap tabular-nums">{amt(o.total, o.currency)}</td><td className="whitespace-nowrap">{formatDateTime(o.updated_at)}</td></tr>)}
          </Table>
        </Section>
        <Section title={`Domains expiring in ${d.domain_renewals.window_days} days`} description={`${num(d.domain_renewals.total)} domains in total · ${num(d.domain_renewals.expired)} expired or in redemption.`}>
          <Table caption="Upcoming domain renewals" head={["Domain", "Expires", "Auto-renew"]} empty={d.domain_renewals.next.length ? undefined : "No domains are due."}>
            {d.domain_renewals.next.map((x) => <tr key={x.id}><td>{x.fqdn}</td><td className="whitespace-nowrap">{formatDate(x.expires_at)}</td><td>{x.auto_renew ? <Badge tone="success" dot>On</Badge> : <Badge tone="warning" dot>Off</Badge>}</td></tr>)}
          </Table>
        </Section>
        <Section title="Marketing sources" description={d.marketing.note}>
          <Table caption="Marketing sources" head={["Campaign", "Source", "Touches", "Customers"]} empty={d.marketing.campaigns.length ? undefined : "No campaign touches in this period."}>
            {d.marketing.campaigns.map((c, i) => <tr key={`${c.campaign}-${i}`}><td>{c.campaign}</td><td>{c.source ?? "—"}</td><td className="tabular-nums">{num(c.touches)}</td><td className="tabular-nums">{num(c.organizations)}</td></tr>)}
          </Table>
        </Section>
      </div>
      <p className="type-body-sm mt-8 text-ink-muted">{d.churn.note} Figures are computed from the live tables and cached for up to a minute.</p>
    </>
  );
}
