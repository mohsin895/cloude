import type { Server as ComputeServer } from "@/lib/compute/types";
import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { buttonVariants, UsageMeter } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { AreaChart } from "@/components/portal/Charts";
import { Back, Denied, KeyValues, Status, Table, Unavailable } from "@/components/portal/Bits";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { METRIC_LABEL, timeLabel } from "@/lib/portal/charts";
import { CYCLE_LABEL, megabytes, money, TYPE_LABEL } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { ServiceDetail, UsageSeries } from "@/lib/portal/types";
import { CancelService, PowerControls } from "./ServiceActions";

export const metadata: Metadata = { title: "Service" };

const SERVER = ["vps", "vds", "gpu", "dedicated"];
const RANGES = [["24h", "24 hours"], ["7d", "7 days"], ["30d", "30 days"]] as const;
const LIST: Record<string, string> = { hosting: "/account/services/hosting", vps: "/account/services/vps", vds: "/account/services/vds", gpu: "/account/services/gpu", dedicated: "/account/services/dedicated", ssl: "/account/ssl", backup: "/account/backups" };

export default async function ServicePage({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<{ metric?: string; range?: string }> }) {
  const { id } = await params;
  const sp = await searchParams;
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("services.view")) return <Denied what="services" />;
  const res = await portal<ServiceDetail>(active.org.id, `services/${id}`);
  if (!res.ok) { if (res.status === 404) notFound(); return <Unavailable detail={res.problem.detail} />; }
  const s = res.data;
  const range = RANGES.some(([r]) => r === sp.range) ? sp.range! : "7d";
  const metric = s.metrics.includes(sp.metric ?? "") ? sp.metric! : s.metrics.find((m) => m.startsWith("cpu")) ?? s.metrics[0];
  const usage = metric ? await portal<UsageSeries>(active.org.id, `services/${id}/usage`, { query: { metric, range } }) : null;
  const server = SERVER.includes(s.type);
  const managedServer = server ? await portal<ComputeServer[]>(active.org.id, "servers") : null;
  const dash = managedServer?.ok ? managedServer.data.find((x) => x.service_id === id && x.managed) : undefined;
  const periodEnd = formatDate(s.billing?.cancel_at ?? s.billing?.next_due_at);
  const pendingJob = s.jobs.some((j) => ["queued", "running", "retrying"].includes(j.status));
  const href = (m: string, r: string) => `/account/service/${id}?metric=${m}&range=${r}`;

  return (
    <>
      <Back href={LIST[s.type] ?? "/account/services"} label={TYPE_LABEL[s.type] ?? "Services"} />
      <PageHeader title={s.name} description={<span className="inline-flex flex-wrap items-center gap-2">{server && s.status === "active" && s.power_state ? <Status value={s.power_state} /> : <Status value={s.status} />}<span>{s.product.name} · {s.plan.name}{s.location ? ` · ${s.location.city}, ${s.location.country_code}` : ""}</span></span>} />
      {s.status === "suspended" ? (
        <div role="alert" className="mb-6 rounded-lg border border-danger/40 bg-danger/5 p-4">
          <p className="type-label text-ink">This service is suspended{s.suspension_reason === "overdue" ? " because an invoice is overdue" : ""}.</p>
          <p className="type-body-sm text-ink-muted">{s.suspension_reason === "overdue" ? <>Pay the <Link className="text-primary underline" href="/account/billing/invoices?status=overdue">overdue invoice</Link> and it will be restored.</> : <>Contact <Link className="text-primary underline" href="/account/support/new">support</Link> to restore it.</>}</p>
        </div>
      ) : null}

      <div className="grid gap-x-6 lg:grid-cols-[2fr_1fr]">
        <div>
          {s.metrics.length ? (
            <Section title="Usage" description="Readings reported by the server or provider.">
              <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <nav aria-label="Metric" className="flex flex-wrap gap-1">
                  {s.metrics.map((m) => <Link key={m} href={href(m, range)} aria-current={m === metric ? "page" : undefined} className="type-label rounded-md px-3 py-1.5 text-ink-muted hover:bg-surface-sunken aria-[current=page]:bg-primary-soft aria-[current=page]:text-primary-soft-ink">{METRIC_LABEL[m] ?? m}</Link>)}
                </nav>
                <nav aria-label="Time range" className="flex gap-1 rounded-md border border-line p-0.5">
                  {RANGES.map(([r, l]) => <Link key={r} href={href(metric!, r)} aria-current={r === range ? "page" : undefined} className="type-label rounded-sm px-2.5 py-1 text-ink-muted aria-[current=page]:bg-surface-sunken aria-[current=page]:text-ink">{l}</Link>)}
                </nav>
              </div>
              {usage?.ok ? (
                <AreaChart title={METRIC_LABEL[usage.data.metric] ?? usage.data.metric} caption={`Average per interval, last ${RANGES.find(([r]) => r === range)?.[1]}`}
                  points={usage.data.points.map((p) => ({ ...timeLabel(p.t, range), value: p.v }))} format={{ kind: "number", unit: usage.data.unit }} ceiling={usage.data.unit === "%" ? 100 : undefined} />
              ) : <p className="type-body-sm text-ink-muted">Usage couldn’t be loaded.</p>}
            </Section>
          ) : server || s.type === "hosting" ? (
            <Section title="Usage"><p className="type-body-md text-ink-muted">No usage readings yet. Charts appear once the server reports CPU, memory and bandwidth.</p></Section>
          ) : null}

          {s.server ? (
            <Section title="Server" action={dash ? <Link href={`/account/servers/${dash.id}`} className={buttonVariants({ size: "sm" })} data-testid="open-server">Open server dashboard</Link> : null}>
              <KeyValues items={[["Hostname", <span key="h" className="type-mono-sm">{s.server.hostname}</span>], ["Operating system", s.server.os], ["Virtualisation", s.server.virtualization.toUpperCase()],
                ["Resources", s.resources ? `${s.resources.vcpu} vCPU · ${megabytes(s.resources.ram_mb)} RAM · ${s.resources.disk_gb} GB disk` : null],
                ...(s.server.gpus.length ? [["GPUs", s.server.gpus.map((g) => `${g.count} × ${g.model} (${g.memory_gb} GB)`).join(", ")] as [string, string]] : []),
                ["Console", s.server.console_available ? "Available" : "Not available for this server"]]} />
              <div className="mt-6">
                <Table caption="IP addresses" head={["IP address", "Version", "Reverse DNS"]}>
                  {s.server.ip_addresses.map((ip) => <tr key={ip.address}><td className="type-mono-sm">{ip.address}{ip.primary ? <span className="type-body-sm ml-2 text-ink-muted">primary</span> : null}</td><td>IPv{ip.version}</td><td className="type-mono-sm">{ip.rdns ?? "—"}</td></tr>)}
                </Table>
              </div>
            </Section>
          ) : null}

          {s.hosting ? (
            <Section title="Hosting account" description={s.hosting.usage_synced_at ? `Usage last updated ${formatDateTime(s.hosting.usage_synced_at)}.` : "Usage has not been reported yet."}>
              <KeyValues items={[["Primary domain", s.hosting.primary_domain], ["Control panel user", <span key="u" className="type-mono-sm">{s.hosting.username}</span>]]} />
              {s.hosting.managed && s.hosting.id ? <Link href={`/account/hosting/${s.hosting.id}`} className={buttonVariants({ size: "sm", className: "mt-4" })} data-testid="open-hosting">Open hosting dashboard</Link> : null}
              {s.hosting.usage ? (
                <div className="mt-6 grid gap-5 sm:grid-cols-2">
                  {s.hosting.disk_limit_mb ? <UsageMeter label="Disk" used={Math.round((s.hosting.usage.disk_mb ?? 0) / 1024 * 10) / 10} total={Math.round(s.hosting.disk_limit_mb / 1024)} unit="GB" /> : null}
                  {s.hosting.bandwidth_limit_mb ? <UsageMeter label="Bandwidth this month" used={Math.round((s.hosting.usage.bandwidth_mb ?? 0) / 1024)} total={Math.round(s.hosting.bandwidth_limit_mb / 1024)} unit="GB" /> : null}
                </div>
              ) : null}
            </Section>
          ) : null}

          {s.specs.length ? (
            <Section title="Plan includes">
              <KeyValues items={s.specs.map((x) => [x.label, `${x.value}${x.unit ? ` ${x.unit}` : ""}`])} />
            </Section>
          ) : null}

          <Section title="Recent operations" description="Power and provisioning requests for this service.">
            {s.jobs.length ? (
              <Table caption="Recent operations" head={["Operation", "Status", "Requested", "Finished"]}>
                {s.jobs.map((j) => <tr key={j.id}><td>{j.operation ? `Power: ${j.operation}` : j.action}</td><td><Status value={j.status} /></td><td>{formatDateTime(j.created_at)}</td><td>{formatDateTime(j.finished_at)}</td></tr>)}
              </Table>
            ) : <p className="type-body-md text-ink-muted">No operations yet.</p>}
          </Section>
        </div>

        <div>
          {server && s.can_manage ? (
            <Section title="Power">
              {s.status !== "active" ? <p className="type-body-md text-ink-muted">Power controls are available while the service is active.</p>
                : pendingJob ? <p className="type-body-md text-ink-muted">An operation is in progress. Controls return when it finishes.</p>
                  : <PowerControls serviceId={s.id} powerState={s.power_state} disabled={false} />}
            </Section>
          ) : null}

          <Section title="Billing">
            {s.billing ? (
              <KeyValues items={[["Price", `${money(s.billing.amount_minor, s.billing.currency)} · ${CYCLE_LABEL[s.billing.cycle] ?? s.billing.cycle}`], ["Next due", formatDate(s.billing.next_due_at)], ["Auto-renew", s.billing.auto_renew ? "On" : "Off"], ["Active since", formatDate(s.activated_at)]]} />
            ) : <p className="type-body-md text-ink-muted">Billed with its domain or plan; see Subscriptions.</p>}
            {active.can("billing.view") ? <p className="type-body-sm mt-4"><Link href="/account/billing/subscriptions" className="text-primary hover:underline">Manage subscriptions</Link></p> : null}
          </Section>

          <Section title="Support">
            <p className="type-body-md text-ink-muted">{s.open_tickets ? `${s.open_tickets} open ticket${s.open_tickets === 1 ? "" : "s"} about this service.` : "No open tickets about this service."}</p>
            {active.can("support.manage") ? <p className="type-body-sm mt-3"><Link href={`/account/support/new?service=${s.id}`} className="text-primary hover:underline">Open a ticket about this service</Link></p> : null}
          </Section>

          {s.can_manage && s.billing && !["terminated", "cancelled"].includes(s.status) ? (
            <Section title="Cancellation"><CancelService serviceId={s.id} pending={Boolean(s.cancel_requested_at)} periodEnd={periodEnd} /></Section>
          ) : null}
        </div>
      </div>
    </>
  );
}
