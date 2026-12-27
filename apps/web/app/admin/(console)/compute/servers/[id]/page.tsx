import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { Back, KeyValues, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { StaffOperation, StaffServer } from "@/lib/compute/staff";
import type { ServerEvent } from "@/lib/compute/types";

export const metadata: Metadata = { title: "Server" };
export const dynamic = "force-dynamic";

const DESTRUCTIVE = ["reinstall", "terminate", "snapshot_restore", "backup_restore"];
const STAFF_ACTIONS: [string, string][] = [["start", "Start"], ["stop", "Shut down"], ["force_stop", "Force stop"], ["reboot", "Reboot"], ["hard_reboot", "Hard reboot"], ["rescue_on", "Rescue on"], ["rescue_off", "Rescue off"],
  ["suspend", "Suspend"], ["unsuspend", "Unsuspend"], ["terminate", "Terminate"]];

export default async function StaffServerPage({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("services.view");
  const { id } = await params;
  const res = await backend<StaffServer & { events: ServerEvent[]; operations: StaffOperation[] }>(`/staff/compute/servers/${id}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const s = res.data;
  const manage = me.permissions.includes("compute.manage");
  const actions = STAFF_ACTIONS.filter(([a]) => (s.actions as string[]).includes(a));
  return (
    <>
      <Back href="/admin/compute/servers" label="Servers" />
      <PageHeader title={s.hostname} description={<span className="inline-flex items-center gap-2"><Status value={s.status} /><span>{s.kind.toUpperCase()} · {s.power_state ?? "power unknown"}</span></span>} />
      <div className="grid gap-6 lg:grid-cols-2">
        <Section title="Server">
          <KeyValues items={[["Organization", <span key="o" className="type-mono-sm">{s.organization_id}</span>], ["Service", s.service_id ? <Link key="s" href={`/admin/services/${s.service_id}`} className="text-primary underline">{s.service_id}</Link> : "—"],
            ["Provider reference", <span key="r" className="type-mono-sm">{s.provider_ref ?? "—"}{s.provider_node ? ` @ ${s.provider_node}` : ""}</span>], ["Resources", `${s.vcpu} vCPU · ${s.ram_mb} MB · ${s.disk_gb} GB`],
            ["Last confirmed by provider", s.synced_at ? formatDateTime(s.synced_at) : "Never"], ["Status note", s.status_message ?? "—"], ["Agent", s.agent.connected ? "Connected" : s.agent.enabled ? "Token issued, not reporting" : "Not set up"]]} />
        </Section>
        {manage && s.managed ? (
          <Section title="Staff actions" description="Each action is queued, sent to the provider and confirmed by reading the server back. Destructive actions need the hostname typed back.">
            <p className="mb-3"><ActionButton area="compute" path={`servers/${s.id}/sync`} label="Re-read from provider" variant="secondary" /></p>
            <div className="flex flex-col gap-3">
              {actions.map(([a, label]) => (
                <details key={a} className="rounded-md border border-line p-3"><summary className="type-label cursor-pointer">{label}</summary>
                  <div className="mt-3"><EntityForm area="compute" path={`servers/${s.id}/actions/${a}`} method="POST" idempotent submitLabel={label} initial={{}} fields={[
                    ...(DESTRUCTIVE.includes(a) ? [{ name: "confirm_hostname", label: `Type ${s.hostname} to confirm`, type: "text" as const, required: true, width: "full" as const }] : []),
                    ...(["suspend", "unsuspend", "terminate"].includes(a) ? [{ name: "reason", label: "Reason", type: "text" as const, width: "full" as const }] : []),
                  ]} /></div></details>
              ))}
            </div>
          </Section>
        ) : null}
      </div>
      <Section title="Recent changes">
        <Table caption="Operations" head={["When", "Change", "Status", ""]} empty="No operations.">
          {s.operations.map((o) => <tr key={o.id}><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td><Link href={`/admin/compute/operations/${o.id}`} className="text-primary underline">{o.label}</Link></td><td><Status value={o.status} />{o.error ? <span className="type-body-sm block text-danger">{o.error}</span> : null}</td><td /></tr>)}
        </Table>
      </Section>
      <Section title="History">
        <Table caption="History" head={["When", "Event", "By"]} empty="Nothing yet.">
          {s.events.map((e) => <tr key={e.id}><td className="whitespace-nowrap">{formatDateTime(e.at)}</td><td>{e.type.replace(/_/g, " ")}{e.to ? ` → ${e.to}` : ""}</td><td>{e.actor}</td></tr>)}
        </Table>
      </Section>
    </>
  );
}
