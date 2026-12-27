import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { StaffRecord, StaffRole } from "@/lib/auth/types";
import { CreateStaffForm, EditStaffForm } from "./StaffForms";

export const metadata: Metadata = { title: "Staff" };

export default async function StaffPage() {
  const me = await requireStaff("staff.manage");
  const [staff, roles] = await Promise.all([
    backend<StaffRecord[]>("/staff/users", { auth: "staff" }),
    backend<StaffRole[]>("/staff/roles", { auth: "staff" }),
  ]);
  const roleList = roles.ok ? roles.data : [];
  return (
    <>
      <PageHeader title="Staff" description="Separate accounts for privileged access. New staff set their own password and must enrol two-factor authentication." />
      <Section title="Accounts">
        <ul className="divide-y divide-line" data-testid="staff-list">
          {(staff.ok ? staff.data : []).map((s) => (
            <li key={s.id}>
              <details className="group py-3">
                <summary className="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3">
                  <span>
                    <span className="type-label text-ink">{s.name}</span> <span className="type-body-sm text-ink-muted">{s.email}</span>
                    <span className="mt-1 flex flex-wrap gap-1">
                      {s.roles.map((r) => <Badge key={r.id} tone="outline">{r.name}</Badge>)}
                      {s.status === "suspended" ? <Badge tone="danger">Suspended</Badge> : null}
                      {!s.mfa_enabled ? <Badge tone="warning">No two-factor</Badge> : null}
                      {!s.password_set ? <Badge tone="info">Invited</Badge> : null}
                      {s.allowed_ips.length ? <Badge tone="neutral">IP restricted</Badge> : null}
                    </span>
                  </span>
                  <span className="type-body-sm text-ink-muted">Last sign-in {formatDateTime(s.last_login_at)}</span>
                </summary>
                <EditStaffForm staff={s} roles={roleList} self={s.id === me.id} />
              </details>
            </li>
          ))}
        </ul>
      </Section>
      <Section title="Add staff"><CreateStaffForm roles={roleList} /></Section>
    </>
  );
}
