import type { Metadata } from "next";
import { Badge, Button } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { backend } from "@/lib/auth/backend";
import { authMethodLabel, formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { IpBlockEntry, Session } from "@/lib/auth/types";
import { staffRevokeSessionAction, unblockIpAction } from "../../actions";
import { BlockIpForm, StaffPasswordForm } from "./SecurityAdminForms";

export const metadata: Metadata = { title: "Security" };

export default async function AdminSecurityPage() {
  const me = await requireStaff();
  const canView = me.permissions.includes("security.view");
  const canManage = me.permissions.includes("security.manage");
  const [sessions, blocks] = await Promise.all([
    backend<Session[]>("/staff/auth/sessions", { auth: "staff" }),
    canView ? backend<IpBlockEntry[]>("/staff/security/ip-blocks", { auth: "staff" }) : null,
  ]);
  return (
    <>
      <PageHeader title="Security" description="Your sessions and password, and platform IP blocks." />
      <Section title="Your sessions" description="Staff sessions end after an hour without activity and after 12 hours at most."
        action={<form action={staffRevokeSessionAction}><Button type="submit" size="sm" variant="secondary">Sign out other sessions</Button></form>}>
        <ul className="divide-y divide-line">
          {(sessions.ok ? sessions.data : []).map((s) => (
            <li key={s.id} className="flex items-center justify-between gap-3 py-3">
              <div><p className="type-label text-ink">{s.label}{s.current ? <Badge tone="success" className="ml-2">This session</Badge> : null}</p>
                <p className="type-body-sm text-ink-muted">{authMethodLabel(s.auth_method)} · {s.ip_address} · last active {formatDateTime(s.last_used_at ?? s.created_at)}</p></div>
              {!s.current ? <form action={staffRevokeSessionAction}><input type="hidden" name="id" value={s.id} /><Button type="submit" size="sm" variant="ghost">Sign out</Button></form> : null}
            </li>
          ))}
        </ul>
      </Section>
      <Section title="Password"><StaffPasswordForm /></Section>
      {canView ? (
        <Section title="Blocked IP addresses" description="Includes addresses blocked automatically for password spraying or credential stuffing.">
          {blocks?.ok && blocks.data.length > 0 ? (
            <ul className="mb-6 divide-y divide-line">
              {blocks.data.map((b) => (
                <li key={b.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                  <div><p className="type-label font-mono text-ink">{b.cidr} {b.automatic ? <Badge tone="warning" className="ml-1">Automatic</Badge> : null}</p>
                    <p className="type-body-sm text-ink-muted">{b.reason} · until {b.expires_at ? formatDateTime(b.expires_at) : "removed"}</p></div>
                  {canManage ? <form action={unblockIpAction}><input type="hidden" name="id" value={b.id} /><Button type="submit" size="sm" variant="ghost">Unblock</Button></form> : null}
                </li>
              ))}
            </ul>
          ) : <p className="type-body-sm mb-6 text-ink-muted">No addresses are blocked.</p>}
          {canManage ? <BlockIpForm /> : null}
        </Section>
      ) : null}
    </>
  );
}
