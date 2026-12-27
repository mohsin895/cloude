import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { Permission, StaffRole } from "@/lib/auth/types";
import { RoleForm } from "./RoleForm";

export const metadata: Metadata = { title: "Roles & permissions" };

export default async function RolesPage() {
  await requireStaff("staff.manage");
  const [roles, perms] = await Promise.all([backend<StaffRole[]>("/staff/roles", { auth: "staff" }), backend<Permission[]>("/staff/permissions", { auth: "staff" })]);
  const permissions = perms.ok ? perms.data : [];
  return (
    <>
      <PageHeader title="Roles & permissions" description="Staff get permissions through roles. Every change is recorded in the activity log." />
      <Section title="Roles">
        <ul className="divide-y divide-line">
          {(roles.ok ? roles.data : []).map((r) => (
            <li key={r.id}>
              <details className="py-3">
                <summary className="flex cursor-pointer list-none flex-wrap items-center justify-between gap-2">
                  <span className="type-label text-ink">{r.name} {r.is_system ? <Badge tone="outline" className="ml-1">Built-in</Badge> : null}</span>
                  <span className="type-body-sm text-ink-muted">{r.permissions.length} permissions · {r.staff_count} staff</span>
                </summary>
                <RoleForm role={r} permissions={permissions} />
              </details>
            </li>
          ))}
        </ul>
      </Section>
      <Section title="Create a role"><RoleForm permissions={permissions} /></Section>
    </>
  );
}
