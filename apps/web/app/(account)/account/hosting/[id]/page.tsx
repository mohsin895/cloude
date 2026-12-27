import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge, UsageMeter } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { AutoRefresh } from "@/components/portal/AutoRefresh";
import { Back, Denied, KeyValues, Status, Table, Unavailable } from "@/components/portal/Bits";
import {
  AddDnsRecord, ClientTerminate, CreateClientAccount, CreateDatabase, CreateFtp, DeleteButton, InstallCertificate, OpenPanel, PanelPassword, SimpleAction,
} from "@/components/hosting/HostingForms";
import { formatDateTime } from "@/lib/auth/format";
import { HOSTING_STATUS, PANEL_LABEL, type DnsRecord, type HostingAccount, type HostingOperation } from "@/lib/hosting/types";
import { getActiveOrg, portal } from "@/lib/portal/org";

export const metadata: Metadata = { title: "Hosting" };
export const dynamic = "force-dynamic";

const TABS = [
  ["overview", "Overview", null], ["databases", "Databases", "databases"], ["ftp", "FTP", "ftp"], ["dns", "DNS", "dns"], ["ssl", "SSL", null],
  ["backups", "Backups", "backups"], ["clients", "Client accounts", "reseller"], ["activity", "Activity", null],
] as const;

const gb = (mb: number | null | undefined) => Math.round(((mb ?? 0) / 1024) * 10) / 10;

export default async function HostingDashboard({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<{ tab?: string }> }) {
  const { id } = await params;
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("services.view")) return <Denied what="hosting" />;
  const res = await portal<HostingAccount>(active.org.id, `hosting/${id}`);
  if (!res.ok) { if (res.status === 404) notFound(); return <Unavailable detail={res.problem.detail} />; }
  const a = res.data;
  const caps = a.capabilities;
  const manage = Boolean(a.can_manage) && a.status === "active";
  const tabs = TABS.filter(([, , cap]) => cap === null || (caps[cap] && (cap !== "reseller" || a.is_reseller)));
  const wanted = (await searchParams).tab ?? "overview";
  const tab = tabs.some(([k]) => k === wanted) ? wanted : "overview";
  const base = `/account/hosting/${a.id}`;
  const panel = a.panel ? PANEL_LABEL[a.panel] : "Control panel";

  return (
    <>
      <Back href={a.service_id ? `/account/service/${a.service_id}` : "/account/services/hosting"} label="Service" />
      <PageHeader title={a.primary_domain}
        description={<span className="inline-flex flex-wrap items-center gap-2"><Status value={a.status} /><span>{HOSTING_STATUS[a.status]}</span>{a.panel ? <span>· {panel}</span> : null}{a.package ? <span>· {a.package}</span> : null}{a.is_reseller ? <Badge tone="info">Reseller</Badge> : null}</span>}
        action={a.status === "active" && caps.sso && a.can_manage ? <OpenPanel account={a.id} /> : a.server?.panel_url && a.managed ? <a href={a.server.panel_url} target="_blank" rel="noopener noreferrer" className="type-label text-primary underline">Open {panel}</a> : null} />

      {a.status === "provisioning" || a.status === "pending" ? <><Notice tone="info" className="mb-6">We are setting up this account on the control panel. It becomes active as soon as the panel confirms it.</Notice><AutoRefresh seconds={10} /></> : null}
      {a.status === "failed" ? <Notice tone="danger" className="mb-6">{a.status_message}</Notice> : null}
      {a.status === "suspended" ? <Notice tone="warning" className="mb-6">This account is suspended on the control panel. Websites and email on it are offline. <Link href="/account/billing/invoices?status=overdue" className="underline">Check for unpaid invoices</Link>.</Notice> : null}
      {a.status_message && a.status === "active" ? <Notice tone="warning" className="mb-6">{a.status_message}</Notice> : null}
      {!a.managed ? <Notice tone="info" className="mb-6">This account is not connected to a control panel server, so it can only be viewed here.</Notice> : null}
      {a.pending_operations > 0 ? <AutoRefresh seconds={8} /> : null}

      {a.managed && ["active", "suspended"].includes(a.status) ? (
        <nav aria-label="Hosting" className="mb-6 overflow-x-auto border-b border-line">
          <ul className="flex min-w-max gap-1">{tabs.map(([k, label]) => (
            <li key={k}><Link href={k === "overview" ? base : `${base}?tab=${k}`} aria-current={tab === k ? "page" : undefined}
              className={`type-label inline-block border-b-2 px-3 py-2 ${tab === k ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{label}</Link></li>
          ))}</ul>
        </nav>
      ) : null}

      {tab === "overview" ? <Overview a={a} manage={manage} /> : null}
      {tab === "databases" ? <Databases org={active.org.id} a={a} manage={manage} /> : null}
      {tab === "ftp" ? <Ftp org={active.org.id} a={a} manage={manage} /> : null}
      {tab === "dns" ? <Dns org={active.org.id} a={a} manage={manage} /> : null}
      {tab === "ssl" ? <Ssl a={a} manage={manage} /> : null}
      {tab === "backups" ? <Backups org={active.org.id} a={a} manage={manage} /> : null}
      {tab === "clients" ? <Clients org={active.org.id} a={a} manage={manage} /> : null}
      {tab === "activity" ? <Activity org={active.org.id} a={a} /> : null}
    </>
  );
}

function Overview({ a, manage }: { a: HostingAccount; manage: boolean }) {
  const u = a.usage ?? {};
  const diskLimit = u.disk_limit_mb ?? a.limits?.disk_mb ?? null;
  const bwLimit = u.bandwidth_limit_mb ?? a.limits?.bandwidth_mb ?? null;
  return (
    <div className="grid gap-6 lg:grid-cols-2">
      <Section title="Account">
        <KeyValues items={[
          ["Control panel user", <span key="u" className="type-mono-sm" data-testid="panel-username">{a.username}</span>],
          ["Server", a.server ? `${a.server.name} (${a.server.hostname})` : "—"],
          ["Server IP", a.server?.ip ?? "—"],
          ["Nameservers", a.server?.nameservers.length ? <span key="ns" className="type-mono-sm">{a.server.nameservers.join(", ")}</span> : "—"],
          ["Confirmed by the panel", a.panel_confirmed_at ? formatDateTime(a.panel_confirmed_at) : "Not yet"],
        ]} />
        {manage && a.capabilities.password ? <div className="mt-6"><PanelPassword account={a.id} /></div> : null}
      </Section>
      <Section title="Usage" description={a.usage_synced_at ? `Reported by the panel ${formatDateTime(a.usage_synced_at)}.` : a.capabilities.usage ? "Not reported yet." : "This control panel does not report usage to us."}
        action={a.capabilities.usage && a.status === "active" ? <SimpleAction account={a.id} sub="refresh" label="Refresh" variant="ghost" /> : null}>
        {a.usage ? (
          <div className="flex flex-col gap-4" data-testid="usage">
            {diskLimit ? <UsageMeter label="Disk" used={gb(u.disk_mb)} total={gb(diskLimit)} unit="GB" /> : <p className="type-body-md">Disk used: {gb(u.disk_mb)} GB (no limit)</p>}
            {bwLimit ? <UsageMeter label="Bandwidth this month" used={gb(u.bandwidth_mb)} total={gb(bwLimit)} unit="GB" /> : u.bandwidth_mb != null ? <p className="type-body-md">Bandwidth this month: {gb(u.bandwidth_mb)} GB</p> : null}
            <KeyValues items={[
              ["Databases", `${u.databases ?? "—"}${a.limits?.databases != null ? ` of ${a.limits.databases}` : ""}`],
              ["FTP accounts", `${u.ftp_accounts ?? "—"}${a.limits?.ftp_accounts != null ? ` of ${a.limits.ftp_accounts}` : ""}`],
            ]} />
          </div>
        ) : <p className="type-body-sm text-ink-muted">No figures yet.</p>}
      </Section>
    </div>
  );
}

async function Databases({ org, a, manage }: { org: string; a: HostingAccount; manage: boolean }) {
  const r = await portal<{ name: string; users: string[]; size_mb: number | null }[]>(org, `hosting/${a.id}/databases`);
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const prefix = String(r.meta.prefix ?? "");
  const limit = r.meta.limit as number | null;
  return (
    <div className="grid gap-6 lg:grid-cols-2">
      <Section title="MySQL databases" description={limit != null ? `${r.data.length} of ${limit} used.` : `${r.data.length} databases.`}>
        <Table caption="Databases" head={["Database", "Users", "Size", ""]} empty={r.data.length ? undefined : "No databases yet."}>
          {r.data.map((d) => (
            <tr key={d.name}><td className="type-mono-sm">{d.name}</td><td className="type-mono-sm">{d.users.join(", ") || "—"}</td><td>{d.size_mb != null ? `${d.size_mb} MB` : "—"}</td>
              <td>{manage ? <DeleteButton account={a.id} sub={`databases/${d.name}`} label="Delete" confirmText={`Delete ${d.name} and all its data? This cannot be undone.`} /> : null}</td></tr>
          ))}
        </Table>
      </Section>
      {manage && (limit == null || r.data.length < limit) ? <Section title="New database"><CreateDatabase account={a.id} prefix={prefix} /></Section> : null}
    </div>
  );
}

async function Ftp({ org, a, manage }: { org: string; a: HostingAccount; manage: boolean }) {
  const r = await portal<{ login: string; directory: string | null; quota_mb: number | null }[]>(org, `hosting/${a.id}/ftp`);
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const limit = r.meta.limit as number | null;
  return (
    <div className="grid gap-6 lg:grid-cols-2">
      <Section title="FTP accounts" description={`Connect to ${a.server?.hostname ?? a.primary_domain} on port 21 with FTPS (explicit TLS).`}>
        <Table caption="FTP accounts" head={["Login", "Folder", ""]} empty={r.data.length ? undefined : "No extra FTP accounts."}>
          {r.data.map((f) => (
            <tr key={f.login}><td className="type-mono-sm">{f.login}</td><td className="type-mono-sm">{f.directory ?? "—"}</td>
              <td>{manage ? <DeleteButton account={a.id} sub={`ftp/${f.login}`} label="Delete" confirmText={`Delete the FTP account ${f.login}? Files stay.`} /> : null}</td></tr>
          ))}
        </Table>
      </Section>
      {manage && (limit == null || r.data.length < limit) ? <Section title="New FTP account"><CreateFtp account={a.id} domain={a.primary_domain} /></Section> : null}
    </div>
  );
}

async function Dns({ org, a, manage }: { org: string; a: HostingAccount; manage: boolean }) {
  const r = await portal<DnsRecord[]>(org, `hosting/${a.id}/dns`);
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <>
      <Section title={`DNS zone for ${a.primary_domain}`} description="Changes take effect at the control panel’s DNS. If your domain uses other nameservers, make changes there instead.">
        <Table caption="DNS records" head={["Type", "Name", "Value", "TTL", ""]} empty={r.data.length ? undefined : "No records to show."}>
          {r.data.map((d) => (
            <tr key={d.id}><td><Badge tone="neutral">{d.type}</Badge></td><td className="type-mono-sm">{d.name}</td>
              <td className="type-mono-sm break-all">{d.priority != null ? `${d.priority} ` : ""}{d.value}</td><td>{d.ttl ?? "—"}</td>
              <td>{manage ? <DeleteButton account={a.id} sub="dns/delete" label="Delete" body={{ id: d.id }} confirmText={`Delete the ${d.type} record ${d.name}?`} /> : null}</td></tr>
          ))}
        </Table>
      </Section>
      {manage ? <Section title="Add a record"><AddDnsRecord account={a.id} domain={a.primary_domain} /></Section> : null}
    </>
  );
}

function Ssl({ a, manage }: { a: HostingAccount; manage: boolean }) {
  if (!a.capabilities.autossl && !a.capabilities.ssl_install) {
    return <Section title="SSL"><p className="type-body-md text-ink-muted">Certificates for this account are managed in the {a.panel ? PANEL_LABEL[a.panel] : "control panel"} itself. <Link href="/account/ssl" className="underline">See your SSL certificates</Link>.</p></Section>;
  }
  return <Section title="SSL certificates">{manage ? <InstallCertificate account={a.id} domain={a.primary_domain} auto={a.capabilities.autossl} manual={a.capabilities.ssl_install} /> : <p className="type-body-sm text-ink-muted">Ask an owner or technical member to change certificates.</p>}</Section>;
}

async function Backups({ org, a, manage }: { org: string; a: HostingAccount; manage: boolean }) {
  const r = await portal<{ name: string; created_at: string | null; size_mb: number | null; status: string | null }[]>(org, `hosting/${a.id}/backups`);
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <Section title="Account backups" description="Full backups made in your home folder by the control panel. Download or restore them from the panel."
      action={manage ? <SimpleAction account={a.id} sub="backups" label="Create a backup now" confirmText="Start a full backup? It may take a while and uses disk space in your account." /> : null}>
      <Table caption="Backups" head={["File", "Created", "Size"]} empty={r.data.length ? undefined : "No backups yet."}>
        {r.data.map((b) => <tr key={b.name}><td className="type-mono-sm">{b.name}</td><td>{b.created_at ? formatDateTime(b.created_at) : b.status ?? "—"}</td><td>{b.size_mb != null ? `${b.size_mb} MB` : "—"}</td></tr>)}
      </Table>
    </Section>
  );
}

async function Clients({ org, a, manage }: { org: string; a: HostingAccount; manage: boolean }) {
  const r = await portal<HostingAccount[]>(org, `hosting/${a.id}/sub-accounts`);
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const limit = r.meta.limit as number | null;
  return (
    <>
      <Section title="Client accounts" description={limit != null ? `${r.data.length} of ${limit} accounts used.` : undefined}>
        <Table caption="Client accounts" head={["Domain", "Username", "Package", "Status", ""]} empty={r.data.length ? undefined : "No client accounts yet."}>
          {r.data.map((s) => (
            <tr key={s.id}><td>{s.primary_domain}</td><td className="type-mono-sm">{s.username}</td><td>{s.package}</td><td><Status value={s.status} /></td>
              <td>{manage ? <span className="flex gap-1">
                {s.status === "active" ? <SimpleAction account={a.id} sub={`sub-accounts/${s.id}/suspend`} label="Suspend" variant="ghost" confirmText={`Suspend ${s.primary_domain}?`} /> : null}
                {s.status === "suspended" ? <SimpleAction account={a.id} sub={`sub-accounts/${s.id}/unsuspend`} label="Reactivate" variant="ghost" /> : null}
                {["active", "suspended"].includes(s.status) ? <ClientTerminate account={a.id} sub={s.id} domain={s.primary_domain} /> : null}
              </span> : null}</td></tr>
          ))}
        </Table>
      </Section>
      {manage && (limit == null || r.data.length < limit) ? <Section title="New client account" description="Created on the same server under your reseller account. The client signs in with a password you set from the panel."><CreateClientAccount account={a.id} /></Section> : null}
    </>
  );
}

async function Activity({ org, a }: { org: string; a: HostingAccount }) {
  const r = await portal<HostingOperation[]>(org, `hosting/${a.id}/operations`);
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <Section title="Changes sent to the control panel" description="Each change is retried automatically if the panel cannot be reached.">
      <Table caption="Activity" head={["When", "Change", "Status", ""]} empty={r.data.length ? undefined : "No changes yet."}>
        {r.data.map((o) => (
          <tr key={o.id} data-testid="operation"><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td>{o.label}{o.summary ? <span className="type-body-sm block text-ink-muted">{o.summary}</span> : null}</td>
            <td><Status value={o.status} />{o.status === "retrying" && o.next_attempt_at ? <span className="type-body-sm block text-ink-muted">Next try {formatDateTime(o.next_attempt_at)}</span> : null}</td>
            <td className="type-body-sm text-danger">{o.error}</td></tr>
        ))}
      </Table>
    </Section>
  );
}
