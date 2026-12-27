import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { AutoRefresh } from "@/components/portal/AutoRefresh";
import { Back, Denied, KeyValues, Status, Table, Unavailable } from "@/components/portal/Bits";
import { AreaChart } from "@/components/portal/Charts";
import { CreateImage, FirewallEditor, ImageActions, PowerControls, RdnsForm, ReinstallForm, SecretReveal } from "@/components/compute/ComputeForms";
import { formatDateTime } from "@/lib/auth/format";
import {
  SERVER_STATUS, type ComputeOperation, type FirewallRule, type GpuSample, type ImageRow, type MetricSample, type OsTemplate, type Server, type ServerEvent, type SshKey,
} from "@/lib/compute/types";
import { getActiveOrg, portal } from "@/lib/portal/org";

export const metadata: Metadata = { title: "Server" };
export const dynamic = "force-dynamic";

const mem = (mb: number | null) => (mb == null ? "—" : mb >= 1024 ? `${Math.round((mb / 1024) * 10) / 10} GB` : `${mb} MB`);
const bytes = (b: number | null | undefined) => (b == null ? "—" : b >= 1e12 ? `${(b / 1e12).toFixed(2)} TB` : b >= 1e9 ? `${(b / 1e9).toFixed(1)} GB` : `${Math.round(b / 1e6)} MB`);
const label = (t: string, range: string) => { const d = new Date(t); return { label: range === "7d" ? `${d.getMonth() + 1}/${d.getDate()}` : `${String(d.getHours()).padStart(2, "0")}:${String(d.getMinutes()).padStart(2, "0")}`, long: d.toLocaleString() }; };

export default async function ServerDashboard({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<{ tab?: string; range?: string }> }) {
  const { id } = await params;
  const sp = await searchParams;
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("services.view")) return <Denied what="servers" />;
  const res = await portal<Server>(active.org.id, `servers/${id}`);
  if (!res.ok) { if (res.status === 404) notFound(); return <Unavailable detail={res.problem.detail} />; }
  const s = res.data;
  const has = (f: string) => s.features.includes(f);
  const manage = Boolean(s.can_manage) && s.status !== "terminated";
  const tabs = ([
    ["overview", "Overview", true], ["snapshots", "Snapshots", has("snapshot")], ["backups", "Backups", has("backup") || has("backup_restore")], ["firewall", "Firewall", has("firewall")],
    ["network", "Network", true], ["monitoring", "Monitoring", true], ["gpu", "GPU", s.kind === "gpu"], ["reinstall", "Reinstall", s.actions.includes("reinstall")], ["activity", "Activity", true],
  ] as const).filter(([, , show]) => show);
  const tab = tabs.some(([k]) => k === sp.tab) ? sp.tab! : "overview";
  const base = `/account/servers/${s.id}`;
  const range = ["1h", "6h", "24h", "7d"].includes(sp.range ?? "") ? sp.range! : "24h";
  const busy = Boolean(s.open_operation) || ["provisioning", "reinstalling", "resizing", "terminating"].includes(s.status);

  return (
    <>
      <Back href={s.service_id ? `/account/service/${s.service_id}` : "/account/services"} label="Service" />
      <PageHeader title={s.hostname} description={<span className="inline-flex flex-wrap items-center gap-2"><Status value={s.status} /><span>{SERVER_STATUS[s.status]}</span>{s.status === "active" ? <Status value={s.power_state} /> : null}<span>· {s.kind.toUpperCase()}</span></span>} />
      {busy ? <><Notice tone="info" className="mb-6">{s.open_operation ? `${s.open_operation.label} is in progress.` : "We are working on this server."} This page updates when the provider confirms it.</Notice><AutoRefresh seconds={8} /></> : null}
      {s.status === "failed" ? <Notice tone="danger" className="mb-6">{s.status_message ?? "Setting up this server failed. Our team has been told."}</Notice> : null}
      {s.status === "suspended" ? <Notice tone="warning" className="mb-6">This server is suspended. <Link href="/account/billing/invoices?status=overdue" className="underline">Check for unpaid invoices</Link>.</Notice> : null}
      {s.status === "rescue" ? <Notice tone="info" className="mb-6">The server is in rescue mode, running from a temporary system. Leave rescue mode to boot from your own disk.</Notice> : null}
      {!s.managed ? <Notice tone="info" className="mb-6">This server is run by our team and cannot be changed from here. Open a support ticket for any change.</Notice> : null}

      <nav aria-label="Server" className="mb-6 overflow-x-auto border-b border-line"><ul className="flex min-w-max gap-1">{tabs.map(([k, l]) => (
        <li key={k}><Link href={k === "overview" ? base : `${base}?tab=${k}`} aria-current={tab === k ? "page" : undefined}
          className={`type-label inline-block border-b-2 px-3 py-2 ${tab === k ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{l}</Link></li>
      ))}</ul></nav>

      {tab === "overview" ? <Overview s={s} manage={manage} /> : null}
      {tab === "snapshots" ? <Images org={active.org.id} s={s} kind="snapshots" manage={manage} /> : null}
      {tab === "backups" ? <Images org={active.org.id} s={s} kind="backups" manage={manage} /> : null}
      {tab === "firewall" ? <Firewall org={active.org.id} s={s} manage={manage} /> : null}
      {tab === "network" ? <Network org={active.org.id} s={s} manage={manage} /> : null}
      {tab === "monitoring" ? <Monitoring org={active.org.id} s={s} range={range} base={base} /> : null}
      {tab === "gpu" ? <Gpu org={active.org.id} s={s} manage={manage} range={range} /> : null}
      {tab === "reinstall" && manage ? <Reinstall org={active.org.id} s={s} /> : null}
      {tab === "activity" ? <Activity org={active.org.id} s={s} /> : null}
    </>
  );
}

function Overview({ s, manage }: { s: Server; manage: boolean }) {
  const v4 = s.ip_addresses.find((i) => i.version === 4 && i.primary) ?? s.ip_addresses.find((i) => i.version === 4);
  return (
    <div className="grid gap-6 lg:grid-cols-2">
      <Section title="Server">
        <KeyValues items={[
          ["Name", <span key="h" className="type-mono-sm" data-testid="server-hostname">{s.hostname}</span>], ["Operating system", s.os?.name ?? "—"],
          ["Resources", `${s.vcpu ?? "—"} vCPU · ${mem(s.ram_mb)} RAM · ${s.disk_gb ?? "—"} GB disk`], ["Main IPv4", v4 ? <span key="ip" className="type-mono-sm" data-testid="server-ip">{v4.address}</span> : "Not assigned yet"],
          ["Bandwidth", s.bandwidth_limit_gb ? `${s.bandwidth_limit_gb} GB per month` : "Not limited"], ["Confirmed by the provider", s.synced_at ? formatDateTime(s.synced_at) : "Not yet"],
        ]} />
        {s.gpu.length ? <p className="type-body-md mt-4" data-testid="server-gpu">{s.gpu.map((g) => `${g.count} × ${g.vendor} ${g.model} (${g.vram_gb} GB VRAM)`).join(", ")}{s.gpu_driver ? ` · driver ${s.gpu_driver.driver ?? "—"}${s.gpu_driver.cuda ? `, CUDA ${s.gpu_driver.cuda}` : ""}` : ""}</p> : null}
      </Section>
      <Section title="Power and recovery" description="Each change is sent to the provider and confirmed before this page shows the result.">
        {manage ? <PowerControls server={s.id} actions={s.actions} /> : <p className="type-body-sm text-ink-muted">Ask an owner or technical member to make changes.</p>}
      </Section>
      {manage && s.managed ? (
        <Section title="Access">
          {s.root_password_pending ? <SecretReveal server={s.id} kind="root-password" label="Show the root password" note="Shown once, then erased from our records. Change it after your first login." /> : <p className="type-body-sm text-ink-muted">No root password is waiting. If you chose SSH keys, sign in with the matching private key.</p>}
          {s.console_available ? <div className="mt-6"><SecretReveal server={s.id} kind="console" label="Open a console session" note="A short-lived VNC-over-WebSocket address and password for a viewer such as noVNC. It expires after about two minutes." /></div> : <p className="type-body-sm mt-4 text-ink-muted">Browser console is not available for this provider.</p>}
        </Section>
      ) : null}
    </div>
  );
}

async function Images({ org, s, kind, manage }: { org: string; s: Server; kind: "snapshots" | "backups"; manage: boolean }) {
  const r = await portal<ImageRow[]>(org, `servers/${s.id}/${kind}`);
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const one = kind === "snapshots" ? "snapshot" : "backup";
  const canRestore = s.features.includes(`${one}_restore`);
  const canDelete = s.features.includes(`${one}_delete`);
  const canCreate = s.features.includes(one) && s.actions.includes(`${one}_create` as never);
  return (
    <div className="grid gap-6 lg:grid-cols-2">
      <Section title={kind === "snapshots" ? "Snapshots" : "Backups"} description={kind === "snapshots" ? "Point-in-time copies of the disk you can restore." : "Copies kept by the provider; some are made automatically."}>
        <Table caption={kind} head={["Name", "Status", "Size", "Created", ""]} empty={r.data.length ? undefined : `No ${kind} yet.`}>
          {r.data.map((i) => (
            <tr key={i.id} data-testid={`${one}-row`}><td>{i.name}{i.automatic ? <Badge tone="neutral" className="ml-2">automatic</Badge> : null}</td><td><Status value={i.status} /></td><td>{i.size_gb != null ? `${i.size_gb} GB` : "—"}</td><td>{i.created_at ? formatDateTime(i.created_at) : "—"}</td>
              <td>{manage && i.status === "ready" ? <ImageActions server={s.id} kind={kind} id={i.id} name={i.name} hostname={s.hostname} canRestore={canRestore && s.status === "active"} canDelete={canDelete && !i.automatic} /> : null}</td></tr>
          ))}
        </Table>
      </Section>
      {manage && canCreate ? <Section title={kind === "snapshots" ? "New snapshot" : "New backup"}><CreateImage server={s.id} kind={kind} /></Section> : null}
    </div>
  );
}

async function Firewall({ org, s, manage }: { org: string; s: Server; manage: boolean }) {
  const r = await portal<{ supported: boolean; rules: FirewallRule[] }>(org, `servers/${s.id}/firewall`);
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <Section title="Firewall" description="Inbound rules applied at the provider, before traffic reaches your server. Outbound traffic is not filtered.">
      {manage && s.actions.includes("firewall") ? <FirewallEditor server={s.id} initial={r.data.rules} /> : (
        <Table caption="Firewall rules" head={["Protocol", "Port", "Allowed from", "Note"]} empty="No rules.">
          {r.data.rules.map((x, i) => <tr key={i}><td>{x.protocol.toUpperCase()}</td><td>{x.port ?? "—"}</td><td className="type-mono-sm">{x.cidrs.join(", ")}</td><td>{x.description ?? "—"}</td></tr>)}
        </Table>
      )}
    </Section>
  );
}

function Network({ s, manage }: { org: string; s: Server; manage: boolean }) {
  return (
    <div className="grid gap-6 lg:grid-cols-2">
      <Section title="IP addresses">
        <Table caption="IP addresses" head={["Address", "Version", "Reverse DNS"]} empty="No addresses yet.">
          {s.ip_addresses.map((i) => <tr key={i.address}><td className="type-mono-sm">{i.address}{i.primary ? <span className="type-body-sm ml-2 text-ink-muted">primary</span> : null}</td><td>IPv{i.version}</td><td className="type-mono-sm">{i.rdns ?? "—"}</td></tr>)}
        </Table>
      </Section>
      {manage && s.actions.includes("rdns") && s.ip_addresses.length ? <Section title="Reverse DNS"><RdnsForm server={s.id} ips={s.ip_addresses} /></Section> : null}
    </div>
  );
}

async function Monitoring({ org, s, range, base }: { org: string; s: Server; range: string; base: string }) {
  const [m, b] = await Promise.all([
    portal<{ samples: MetricSample[] }>(org, `servers/${s.id}/metrics`, { query: { range } }),
    portal<{ limit_gb: number | null; month: string; provider_in_bytes: number | null; provider_out_bytes: number | null; daily: { day: string; in_bytes: number; out_bytes: number }[] }>(org, `servers/${s.id}/bandwidth`),
  ]);
  if (!m.ok) return <Unavailable detail={m.problem.detail} />;
  const samples = m.data.samples;
  const sources = (m.meta.sources as string[] | undefined) ?? [];
  const series = (pick: (x: MetricSample) => number | null) => samples.map((x) => ({ x, v: pick(x) })).filter((p): p is { x: MetricSample; v: number } => p.v != null).map((p) => ({ ...label(p.x.sampled_at, range), value: p.v }));
  const cpu = series((x) => x.cpu_pct);
  const ram = series((x) => (x.mem_used_mb != null && x.mem_total_mb ? Math.round((x.mem_used_mb / x.mem_total_mb) * 1000) / 10 : null));
  const disk = series((x) => x.disk_used_gb);
  const net = series((x) => (x.net_out_bytes != null ? x.net_out_bytes / 1e6 : null));
  return (
    <>
      <nav aria-label="Time range" className="mb-4 flex w-fit gap-1 rounded-md border border-line p-0.5">{["1h", "6h", "24h", "7d"].map((r) => (
        <Link key={r} href={`${base}?tab=monitoring&range=${r}`} aria-current={r === range ? "page" : undefined} className="type-label rounded-sm px-2.5 py-1 text-ink-muted aria-[current=page]:bg-surface-sunken aria-[current=page]:text-ink">{r}</Link>
      ))}</nav>
      <p className="type-body-sm mb-4 text-ink-muted">{sources.length ? `Figures come from ${sources.join(" and ")}.` : "No figures yet."} {sources.includes("agent") ? "" : "Memory and disk figures need the optional monitoring agent."}</p>
      <div className="grid gap-6 lg:grid-cols-2">
        {cpu.length ? <AreaChart title="CPU" caption={`Last ${range}`} points={cpu} format={{ kind: "number", unit: "%" }} ceiling={100} /> : <Section title="CPU"><p className="type-body-sm text-ink-muted">No CPU readings in this period.</p></Section>}
        {ram.length ? <AreaChart title="Memory in use" caption="From the monitoring agent" points={ram} format={{ kind: "number", unit: "%" }} ceiling={100} /> : <Section title="Memory"><p className="type-body-sm text-ink-muted">Memory is reported by the monitoring agent only.</p></Section>}
        {disk.length ? <AreaChart title="Disk used" caption="From the monitoring agent" points={disk} format={{ kind: "number", unit: "GB" }} /> : null}
        {net.length ? <AreaChart title="Outgoing traffic" caption="Per sample" points={net} format={{ kind: "number", unit: "MB" }} /> : null}
      </div>
      <Section title="Bandwidth this month" description={b.ok && b.data.limit_gb ? `Your plan includes ${b.data.limit_gb} GB.` : "No monthly limit."}>
        {b.ok ? <KeyValues items={[["Month", b.data.month], ["Incoming", bytes(b.data.provider_in_bytes)], ["Outgoing", bytes(b.data.provider_out_bytes)]]} /> : <Unavailable detail={b.problem.detail} />}
      </Section>
    </>
  );
}

async function Gpu({ org, s, manage, range }: { org: string; s: Server; manage: boolean; range: string }) {
  const m = await portal<{ gpu: GpuSample[] }>(org, `servers/${s.id}/metrics`, { query: { range } });
  const pts = m.ok ? m.data.gpu.filter((g) => g.gpu_index === 0).map((g) => ({ ...label(g.sampled_at, range), value: g.utilization_pct })) : [];
  return (
    <div className="grid gap-6 lg:grid-cols-2">
      <Section title="GPU allocation" description="These GPUs are reserved for this server only, from the moment it is confirmed until it is terminated.">
        {s.gpu.length ? <Table caption="GPUs" head={["Model", "Memory", "Count"]}>{s.gpu.map((g) => <tr key={g.model}><td>{g.vendor} {g.model}</td><td>{g.vram_gb} GB</td><td>{g.count}</td></tr>)}</Table> : <p className="type-body-sm text-ink-muted">No GPU is allocated.</p>}
        {s.gpu_driver ? <p className="type-body-md mt-4">Driver image: {s.gpu_driver.driver ?? "—"}{s.gpu_driver.cuda ? ` · CUDA ${s.gpu_driver.cuda}` : ""}</p> : null}
      </Section>
      <Section title="Utilisation and billing" description="Providers do not report GPU load. Install the monitoring agent to see utilisation and be billed for busy hours where your plan includes them.">
        {pts.length ? <AreaChart title="GPU 0 utilisation" points={pts} format={{ kind: "number", unit: "%" }} ceiling={100} /> : <p className="type-body-sm text-ink-muted">{s.agent.connected ? "No readings in this period." : "The monitoring agent is not connected."}</p>}
        {manage && s.status === "active" ? <div className="mt-6"><SecretReveal server={s.id} kind="agent" label={s.agent.connected ? "Issue a new agent token" : "Create an agent token"} note="The token is shown once and can only send resource figures for this server. It cannot run anything on it. Install steps are in the Nelsis docs." /></div> : null}
      </Section>
    </div>
  );
}

async function Reinstall({ org, s }: { org: string; s: Server }) {
  const [imgs, keys] = await Promise.all([portal<{ os_templates: OsTemplate[] }>(org, `servers/${s.id}/images`), portal<SshKey[]>(org, "ssh-keys")]);
  if (!imgs.ok) return <Unavailable detail={imgs.problem.detail} />;
  return (
    <Section title="Reinstall" description="Install a fresh operating system. The IP addresses stay the same.">
      {imgs.data.os_templates.length ? <ReinstallForm server={s.id} hostname={s.hostname} templates={imgs.data.os_templates} keys={keys.ok ? keys.data : []} /> : <p className="type-body-sm text-ink-muted">No images are available right now.</p>}
    </Section>
  );
}

async function Activity({ org, s }: { org: string; s: Server }) {
  const [ops, ev] = await Promise.all([portal<ComputeOperation[]>(org, `servers/${s.id}/operations`), portal<ServerEvent[]>(org, `servers/${s.id}/events`)]);
  return (
    <div className="grid gap-6 lg:grid-cols-2">
      <Section title="Changes sent to the provider" description="Each change is retried automatically if the provider cannot be reached.">
        {ops.ok ? <Table caption="Changes" head={["When", "Change", "Status"]} empty={ops.data.length ? undefined : "No changes yet."}>
          {ops.data.map((o) => <tr key={o.id} data-testid="operation"><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td>{o.label}{o.error ? <span className="type-body-sm block text-danger">{o.error}</span> : null}</td>
            <td><Status value={o.status} />{o.status === "retrying" && o.next_attempt_at ? <span className="type-body-sm block text-ink-muted">Next try {formatDateTime(o.next_attempt_at)}</span> : null}</td></tr>)}
        </Table> : <Unavailable detail={ops.problem.detail} />}
      </Section>
      <Section title="History">
        {ev.ok ? <Table caption="History" head={["When", "What", "By"]} empty="Nothing yet.">
          {ev.data.map((e) => <tr key={e.id}><td className="whitespace-nowrap">{formatDateTime(e.at)}</td><td>{e.type.replace(/_/g, " ")}{e.to ? ` → ${e.to}` : ""}</td><td>{e.actor}</td></tr>)}
        </Table> : <Unavailable detail={ev.problem.detail} />}
      </Section>
    </div>
  );
}
