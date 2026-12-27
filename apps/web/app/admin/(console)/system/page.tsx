import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { PolicyForm, SettingsGroupForm, type Policy, type SettingKey } from "@/components/mgmt/SettingsForms";
import { Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "System settings" };
export const dynamic = "force-dynamic";
type Group = { group: string; label: string; description: string; keys: SettingKey[] };

export default async function System() {
  await requireStaff("system.settings");
  const [s, p] = await Promise.all([
    backend<{ groups: Group[] }>("/staff/mgmt/settings", { auth: "staff" }),
    backend<{ policies: Policy[] }>("/staff/mgmt/approval-policies", { auth: "staff" }),
  ]);
  if (!s.ok) return <Unavailable detail={s.problem.detail} />;
  const perms = await backend<{ name: string }[] | { permissions: { name: string }[] }>("/staff/permissions", { auth: "staff" });
  const names = perms.ok ? (Array.isArray(perms.data) ? perms.data : (perms.data.permissions ?? [])).map((x) => x.name) : [];
  return (
    <>
      <PageHeader title="System settings" description="Everything here is stored in the database and read by the platform at run time; no change needs a deployment. Every change is recorded in the audit history with who made it." action={<span className="flex gap-4"><Link className="type-label text-primary hover:underline" href="/admin/manage/feature-flags">Feature flags</Link><Link className="type-label text-primary hover:underline" href="/admin/settings/payments">Payment methods</Link></span>} />
      {s.data.groups.map((g) => <Section key={g.group} title={g.label} description={g.description}><SettingsGroupForm group={g.group} keys={g.keys} /></Section>)}
      <div id="policies">
        <Section title="Approval policies" description="Which actions need a second person, from what amount, and who may approve. The person who asks can never approve their own request. With no policy, or a policy switched off, the action runs directly.">
          {p.ok ? <div className="flex flex-col gap-4">{p.data.policies.map((x) => <PolicyForm key={x.action} policy={x} permissions={names} currencies={["BDT", "USD"]} />)}</div> : <Unavailable detail={p.problem.detail} />}
        </Section>
      </div>
    </>
  );
}
