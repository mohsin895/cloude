import type { Metadata } from "next";
import Link from "next/link";
import { Badge, StatCard } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Pager, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { num } from "@/lib/mgmt/format";
import type { Pagination } from "@/lib/mgmt/types";

export const metadata: Metadata = { title: "Security center" };
export const dynamic = "force-dynamic";
type Summary = {
  threshold: number; events_24h: Record<string, number>; recent_events: { id: string; type: string; severity: string; actor_type: string | null; ip: string | null; created_at: string }[];
  failed_logins_24h: number; successful_logins_24h: number; suspicious_ips: { ip: string; failures: number; accounts: number; last_at: string }[]; active_ip_blocks: number; open_abuse_reports: number;
  staff_without_mfa: { id: string; name: string; email: string }[]; locked_users: number; staff_total: number; pending_approvals: number;
};
type Attempt = { id: string; email: string | null; ip: string | null; succeeded: boolean; guard: string; failure_reason: string | null; attempted_at: string };

export default async function SecurityCenter({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("security.view");
  const q = await searchParams;
  const [s, a] = await Promise.all([
    backend<Summary>("/staff/mgmt/security/summary", { auth: "staff" }),
    backend<Attempt[]>(`/staff/mgmt/security/login-attempts?${new URLSearchParams({ page: q.page ?? "1", ...(q.ok ? { ok: q.ok } : {}), ...(q.q ? { q: q.q } : {}) })}`, { auth: "staff" }),
  ]);
  if (!s.ok) return <Unavailable detail={s.problem.detail} />;
  const d = s.data;
  const sev = Object.entries(d.events_24h).map(([k, v]) => `${v} ${k}`).join(" · ") || "None";
  return (
    <>
      <PageHeader title="Security center" description="What needs attention across sign-ins, staff protection, blocks and abuse. Built from the platform’s own records." action={me.permissions.includes("security.manage") ? <Link className="type-label text-primary hover:underline" href="/admin/manage/abuse-reports">Abuse reports</Link> : null} />
      <section aria-label="Key figures" className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Failed sign-ins (24 h)" value={num(d.failed_logins_24h)} hint={`${num(d.successful_logins_24h)} successful`} />
        <StatCard label="Addresses over the alert level" value={num(d.suspicious_ips.length)} hint={`${d.threshold}+ failures in 24 h (a setting)`} />
        <StatCard label="Staff without MFA" value={num(d.staff_without_mfa.length)} hint={`of ${num(d.staff_total)} active staff`} />
        <StatCard label="Locked customer accounts" value={num(d.locked_users)} hint={`${num(d.active_ip_blocks)} address blocks active`} />
        <StatCard label="Open abuse reports" value={num(d.open_abuse_reports)} />
        <StatCard label="Approvals waiting" value={num(d.pending_approvals)} hint="Second-person decisions" />
        <StatCard label="Security events (24 h)" value={sev} />
      </section>
      <div className="mt-8 grid gap-8 xl:grid-cols-2">
        <Section title="Addresses with many failed sign-ins" description="Block an address from the activity log’s security tools if it is hostile.">
          <Table caption="Suspicious addresses" head={["Address", "Failures", "Accounts tried", "Last"]} empty="No address is over the alert level.">
            {d.suspicious_ips.map((x) => <tr key={x.ip}><td className="font-mono">{x.ip}</td><td className="tabular-nums">{x.failures}</td><td className="tabular-nums">{x.accounts}</td><td className="whitespace-nowrap">{formatDateTime(x.last_at)}</td></tr>)}
          </Table>
        </Section>
        <Section title="Staff without MFA" description="Staff sign-in requires MFA; an account here cannot reach the console until it is set up.">
          <Table caption="Staff without MFA" head={["Name", "Email"]} empty="Every active staff account has MFA.">
            {d.staff_without_mfa.map((x) => <tr key={x.id}><td>{x.name}</td><td>{x.email}</td></tr>)}
          </Table>
        </Section>
      </div>
      <Section title="Recent security events">
        <Table caption="Security events" head={["When", "Event", "Severity", "Source", "Address"]} empty="No events recorded.">
          {d.recent_events.map((e) => <tr key={e.id}><td className="whitespace-nowrap">{formatDateTime(e.created_at)}</td><td>{e.type}</td><td><Badge tone={e.severity === "critical" || e.severity === "high" ? "danger" : e.severity === "medium" ? "warning" : "neutral"} dot>{e.severity}</Badge></td><td>{e.actor_type ?? "—"}</td><td className="font-mono">{e.ip ?? "—"}</td></tr>)}
        </Table>
      </Section>
      <Section title="Sign-in attempts">
        <form className="mb-4 flex flex-wrap items-end gap-3" action="/admin/security-center">
          <label className="type-body-sm flex flex-col gap-1">Email or address<input name="q" defaultValue={q.q ?? ""} className="h-10 w-60 rounded-md border border-line bg-surface px-3" /></label>
          <label className="type-body-sm flex flex-col gap-1">Result<select name="ok" defaultValue={q.ok ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option><option value="false">Failed</option><option value="true">Succeeded</option></select></label>
          <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
        </form>
        {a.ok ? (
          <>
            <Table caption="Sign-in attempts" head={["When", "Who", "Address", "Area", "Result"]} empty="No attempts match.">
              {a.data.map((x) => <tr key={x.id}><td className="whitespace-nowrap">{formatDateTime(x.attempted_at)}</td><td>{x.email ?? "—"}</td><td className="font-mono">{x.ip ?? "—"}</td><td>{x.guard}</td><td>{x.succeeded ? <Badge tone="success" dot>Succeeded</Badge> : <Badge tone="danger" dot>Failed</Badge>}{x.failure_reason ? <span className="type-body-sm ml-2 text-ink-muted">{x.failure_reason}</span> : null}</td></tr>)}
            </Table>
            <Pager base="/admin/security-center" current={q} pagination={a.meta.pagination as Pagination | undefined} />
          </>
        ) : <Unavailable detail={a.problem.detail} />}
      </Section>
    </>
  );
}
