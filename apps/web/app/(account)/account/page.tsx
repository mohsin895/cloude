import type { Metadata } from "next";
import Link from "next/link";
import { Button, EmptyState, Icon, StatCard, UsageMeter } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { BarChart } from "@/components/portal/Charts";
import { Status, Unavailable } from "@/components/portal/Bits";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { requireCustomer } from "@/lib/auth/session";
import { monthLabel } from "@/lib/portal/charts";
import { megabytes, money, TYPE_LABEL } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { Dashboard, Spending } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Overview" };

export default async function OverviewPage({ searchParams }: { searchParams: Promise<{ welcome?: string }> }) {
  const me = await requireCustomer();
  const { welcome } = await searchParams;
  const active = await getActiveOrg();
  if (!active) {
    return (
      <>
        <PageHeader title={`Welcome, ${me.name.split(" ")[0]}`} />
        <EmptyState icon={<Icon name="team" />} title="Create an organisation to get started" description="Services, invoices and tickets belong to an organisation, so you can share them with your team." action={<Link href="/account/organizations"><Button>Create organisation</Button></Link>} />
      </>
    );
  }
  const id = active.org.id;
  const [dash, spending] = await Promise.all([
    portal<Dashboard>(id, "dashboard"),
    active.can("billing.view") ? portal<Spending>(id, "billing/spending", { query: { months: 12 } }) : null,
  ]);
  if (!dash.ok) return <><PageHeader title="Overview" /><Unavailable detail={dash.problem.detail} /></>;
  const d = dash.data;
  const outstanding = d.billing?.outstanding ?? [];
  const series = spending?.ok ? spending.data.series[0] : undefined;
  const byType = spending?.ok ? spending.data.by_type[0] : undefined;
  const expiring = d.domain_alerts?.length ?? 0;

  return (
    <>
      <PageHeader title="Overview" description={<>Everything in <strong className="text-ink">{d.organization.name}</strong> at a glance.</>} />
      {welcome ? <Notice tone="success" className="mb-6">Welcome to NELSIS CLOUD. Turn on two-factor authentication in the Security center to protect your account.</Notice> : null}

      <div className="mb-8 grid gap-4 sm:grid-cols-2 xl:grid-cols-4" data-testid="kpis">
        {d.services ? <Link href="/account/services"><StatCard label="Active services" value={d.services.active} hint={`${d.services.total} in total${d.services.by_status.suspended ? ` · ${d.services.by_status.suspended} suspended` : ""}`} icon={<Icon name="services" />} /></Link> : null}
        {d.billing ? (
          <Link href="/account/billing/invoices?status=open">
            <StatCard label="Outstanding balance" value={outstanding.length ? outstanding.map((o) => money(o.amount_minor, o.currency)).join(" + ") : money(0, active.org.default_currency)}
              hint={d.billing.upcoming_invoices.some((i) => i.overdue) ? "Includes overdue invoices" : outstanding.length ? "Across unpaid invoices" : "Nothing to pay"} deltaTone={d.billing.upcoming_invoices.some((i) => i.overdue) ? "bad" : "neutral"} icon={<Icon name="billing" />} />
          </Link>
        ) : null}
        {d.support ? <Link href="/account/support"><StatCard label="Open tickets" value={d.support.open} hint={d.support.awaiting_you ? `${d.support.awaiting_you} waiting for your reply` : "None waiting for you"} icon={<Icon name="support" />} /></Link> : null}
        {d.domain_alerts ? <Link href="/account/domains?expiring_within=60"><StatCard label="Domains needing attention" value={expiring} hint="Expired or expiring within 60 days" icon={<Icon name="domain" />} /></Link> : null}
        {!d.services && d.billing ? <Link href="/account/billing/wallet"><StatCard label="Wallet" value={d.billing.wallets.length ? d.billing.wallets.map((w) => money(w.balance_minor, w.currency)).join(" · ") : money(0, active.org.default_currency)} icon={<Icon name="wallet" />} /></Link> : null}
      </div>

      {series ? (
        <Section title="Spending" description="Payments received per month over the last 12 months." action={<Link href="/account/billing" className="type-label text-primary hover:underline">Billing overview</Link>}>
          <div className="grid gap-6 lg:grid-cols-[2fr_1fr]">
            <BarChart title={`Monthly spending (${series.currency})`} points={series.points.map((p) => ({ ...monthLabel(p.month), value: p.amount_minor }))} format={{ kind: "money", currency: series.currency }} labelHead="Month" />
            {byType && byType.types.length ? (
              <div>
                <p className="type-label mb-3 text-ink">By service type</p>
                <ul className="flex flex-col gap-3">
                  {byType.types.slice(0, 6).map((t) => {
                    const total = byType.types.reduce((a, b) => a + b.amount_minor, 0) || 1;
                    return (
                      <li key={t.type}>
                        <div className="type-body-sm mb-1 flex justify-between gap-2"><span className="text-ink">{TYPE_LABEL[t.type] ?? t.type}</span><span className="tabular-nums text-ink-muted">{money(t.amount_minor, byType.currency)}</span></div>
                        <div className="h-1.5 rounded-full bg-surface-sunken"><div className="h-full rounded-full bg-[var(--chart-1)]" style={{ width: `${(t.amount_minor / total) * 100}%` }} /></div>
                      </li>
                    );
                  })}
                </ul>
              </div>
            ) : null}
          </div>
        </Section>
      ) : null}

      <div className="grid gap-x-6 lg:grid-cols-2">
        {d.servers ? (
          <Section title="Server status" action={<Link href="/account/services?type=vps" className="type-label text-primary hover:underline">All servers</Link>}>
            {d.servers.length ? (
              <ul className="divide-y divide-line" data-testid="server-status">
                {d.servers.map((s) => (
                  <li key={s.id} className="flex items-center justify-between gap-3 py-3">
                    <div className="min-w-0">
                      <Link href={`/account/service/${s.id}`} className="type-label text-ink hover:underline">{s.name}</Link>
                      <p className="type-body-sm truncate text-ink-muted">{TYPE_LABEL[s.type]} · {s.primary_ip ?? "no IP yet"}{s.location ? ` · ${s.location.city}` : ""}</p>
                    </div>
                    <div className="flex shrink-0 gap-1.5">{s.status === "active" && s.power_state ? <Status value={s.power_state} /> : <Status value={s.status} />}</div>
                  </li>
                ))}
              </ul>
            ) : <p className="type-body-md text-ink-muted">No servers yet.</p>}
          </Section>
        ) : null}

        {d.domain_alerts ? (
          <Section title="Domain expiry alerts" action={<Link href="/account/domains" className="type-label text-primary hover:underline">All domains</Link>}>
            {d.domain_alerts.length ? (
              <ul className="divide-y divide-line">
                {d.domain_alerts.map((a) => (
                  <li key={a.id} className="flex items-center justify-between gap-3 py-3">
                    <div>
                      <Link href={`/account/domains/${a.id}`} className="type-label text-ink hover:underline">{a.fqdn}</Link>
                      <p className="type-body-sm text-ink-muted">{a.days_to_expiry !== null && a.days_to_expiry < 0 ? `Expired ${formatDate(a.expires_at)}` : `Expires ${formatDate(a.expires_at)} · in ${a.days_to_expiry} days`}{a.auto_renew ? " · auto-renew on" : " · auto-renew off"}</p>
                    </div>
                    <Status value={a.status} />
                  </li>
                ))}
              </ul>
            ) : <p className="type-body-md text-ink-muted">No domains expire in the next 60 days.</p>}
          </Section>
        ) : null}

        {d.billing ? (
          <Section title="Upcoming invoices" action={<Link href="/account/billing/invoices" className="type-label text-primary hover:underline">All invoices</Link>}>
            {d.billing.upcoming_invoices.length ? (
              <ul className="divide-y divide-line">
                {d.billing.upcoming_invoices.map((i) => (
                  <li key={i.id} className="flex items-center justify-between gap-3 py-3">
                    <div>
                      <Link href={`/account/billing/invoices/${i.id}`} className="type-label text-ink hover:underline">{i.number}</Link>
                      <p className="type-body-sm text-ink-muted">Due {formatDate(i.due_at)}</p>
                    </div>
                    <div className="text-right"><p className="type-label tabular-nums text-ink">{money(i.balance_minor, i.currency)}</p>{i.overdue ? <Status value="overdue" /> : null}</div>
                  </li>
                ))}
              </ul>
            ) : <p className="type-body-md text-ink-muted">No unpaid invoices.</p>}
          </Section>
        ) : null}

        {d.billing ? (
          <Section title="Recent transactions" action={<Link href="/account/billing/payments" className="type-label text-primary hover:underline">All payments</Link>}>
            {d.billing.recent_transactions.length ? (
              <ul className="divide-y divide-line">
                {d.billing.recent_transactions.map((t) => (
                  <li key={t.id} className="flex items-center justify-between gap-3 py-3">
                    <div><p className="type-label text-ink">{(t.method ?? "Payment").replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase())}</p><p className="type-body-sm text-ink-muted">{formatDateTime(t.at)}</p></div>
                    <div className="flex items-center gap-2"><span className="type-label tabular-nums text-ink">{money(t.amount_minor, t.currency)}</span><Status value={t.status} /></div>
                  </li>
                ))}
              </ul>
            ) : <p className="type-body-md text-ink-muted">No payments yet.</p>}
          </Section>
        ) : null}

        {d.email ? (
          <Section title="Email usage" action={<Link href="/account/email" className="type-label text-primary hover:underline">Business email</Link>}>
            {d.email.domains ? (
              <>
                {d.email.used_mb !== null ? <UsageMeter label="Mailbox storage" used={Math.round(d.email.used_mb / 1024 * 10) / 10} total={Math.round(d.email.quota_mb / 1024 * 10) / 10} unit="GB" /> : <p className="type-body-sm text-ink-muted">Storage figures appear after the mail server reports usage.</p>}
                <p className="type-body-sm mt-3 text-ink-muted">{d.email.mailboxes} mailbox{d.email.mailboxes === 1 ? "" : "es"} on {d.email.domains} domain{d.email.domains === 1 ? "" : "s"} · {megabytes(d.email.quota_mb)} allocated</p>
              </>
            ) : <p className="type-body-md text-ink-muted">No business email yet.</p>}
          </Section>
        ) : null}

        {d.support ? (
          <Section title="Support tickets" action={<Link href="/account/support/new" className="type-label text-primary hover:underline">New ticket</Link>}>
            {d.support.recent.length ? (
              <ul className="divide-y divide-line">
                {d.support.recent.map((t) => (
                  <li key={t.id} className="flex items-center justify-between gap-3 py-3">
                    <div className="min-w-0"><Link href={`/account/support/${t.id}`} className="type-label block truncate text-ink hover:underline">{t.subject}</Link><p className="type-body-sm text-ink-muted">{t.number} · updated {formatDateTime(t.updated_at)}</p></div>
                    <Status value={t.status} />
                  </li>
                ))}
              </ul>
            ) : <p className="type-body-md text-ink-muted">No tickets. We’re here if you need us.</p>}
          </Section>
        ) : null}

        <Section title="Notifications" action={<Link href="/account/notifications" className="type-label text-primary hover:underline">All notifications</Link>}>
          {d.notifications.latest.length ? (
            <ul className="divide-y divide-line">
              {d.notifications.latest.map((n) => (
                <li key={n.id} className="flex items-start justify-between gap-3 py-3">
                  <p className={`type-body-md ${n.read ? "text-ink-muted" : "text-ink"}`}>{!n.read ? <span className="mr-2 inline-block size-2 rounded-full bg-primary align-middle" aria-label="Unread" /> : null}{n.title ?? "Notification"}</p>
                  <span className="type-body-sm shrink-0 text-ink-subtle">{formatDate(n.at)}</span>
                </li>
              ))}
            </ul>
          ) : <p className="type-body-md text-ink-muted">You’re all caught up.</p>}
        </Section>
      </div>

      {d.services && Object.keys(d.services.by_type).length ? (
        <Section title="Services by type">
          <ul className="flex flex-wrap gap-2">
            {Object.entries(d.services.by_type).map(([t, n]) => (
              <li key={t}><Link href={["hosting", "vps", "vds", "gpu", "dedicated"].includes(t) ? `/account/services/${t}` : t === "domain" ? "/account/domains" : t === "email" ? "/account/email" : t === "ssl" ? "/account/ssl" : t === "backup" ? "/account/backups" : `/account/services?type=${t}`}
                className="type-label inline-flex items-center gap-2 rounded-full border border-line px-3 py-1.5 text-ink hover:bg-surface-sunken">{TYPE_LABEL[t] ?? t}<span className="tabular-nums text-ink-muted">{n}</span></Link></li>
            ))}
          </ul>
        </Section>
      ) : null}
    </>
  );
}
