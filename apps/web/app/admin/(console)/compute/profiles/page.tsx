import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { ComputeNav } from "@/components/admin/ComputeNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { Profile, StaffAccount } from "@/lib/compute/staff";

export const metadata: Metadata = { title: "Plan profiles" };
export const dynamic = "force-dynamic";

type Opt = { id: string; label: string };

export default async function Profiles() {
  const me = await requireStaff("services.view");
  const [res, acc] = await Promise.all([backend<Profile[]>("/staff/compute/profiles", { auth: "staff" }), backend<StaffAccount[]>("/staff/compute/accounts", { auth: "staff" })]);
  const manage = me.permissions.includes("compute.manage");
  const meta = (res.ok ? res.meta : {}) as { plans?: Opt[]; locations?: Opt[]; gpu_models?: Opt[] };
  const spec = (p: Profile) => (typeof p.spec === "string" ? JSON.parse(p.spec) : p.spec) as Record<string, string | number>;
  return (
    <>
      <PageHeader title="Plan profiles" description="Links a catalogue plan to what the provider actually creates. Customers can only order a server plan that has an active profile." />
      <ComputeNav active="/admin/compute/profiles" />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Section title="Profiles">
          <Table caption="Profiles" head={["Plan", "Account", "Type", "Specification", "State", ""]} empty={res.data.length ? undefined : "No profiles yet."}>
            {res.data.map((p) => { const s = spec(p); return (
              <tr key={p.id} data-testid="compute-profile"><td>{p.plan}</td><td>{p.account}</td><td>{p.kind.toUpperCase()}</td>
                <td className="type-body-sm">{s.vcpu ?? "—"} vCPU · {s.ram_mb ?? "—"} MB · {s.disk_gb ?? "—"} GB{s.plan ? ` · ${s.plan}` : ""}{s.gpu_model_id ? ` · ${s.gpu_count ?? 1} GPU` : ""}</td>
                <td><Badge tone={p.active ? "success" : "neutral"} dot>{p.active ? "active" : "inactive"}</Badge></td>
                <td>{manage ? <ActionButton area="compute" path={`profiles/${p.id}`} method="PATCH" body={{ active: !p.active }} label={p.active ? "Deactivate" : "Activate"} /> : null}</td></tr>
            ); })}
          </Table>
        </Section>
      )}
      {manage && res.ok ? (
        <Section title="Add a profile" description="Hetzner Cloud: name the server type (for example cx22). Proxmox: set the node, the template VM is chosen per image, and the IP comes from the guest agent after boot. GPU profiles need a Proxmox account and a GPU model.">
          <EntityForm area="compute" path="profiles" method="POST" submitLabel="Save profile" resetOnSave initial={{ kind: "vps" }} fields={[
            { name: "plan_id", label: "Catalogue plan", type: "select", required: true, options: (meta.plans ?? []).map((o) => ({ value: o.id, label: o.label })), width: "half" },
            { name: "provider_account_id", label: "Provider account", type: "select", required: true, options: acc.ok ? acc.data.map((a) => ({ value: a.id, label: a.label })) : [], width: "half" },
            { name: "kind", label: "Type", type: "select", required: true, options: ["vps", "vds", "gpu", "dedicated"].map((v) => ({ value: v, label: v.toUpperCase() })), width: "third" },
            { name: "location_id", label: "Location", type: "select", options: (meta.locations ?? []).map((o) => ({ value: o.id, label: o.label })), empty: "Any", width: "third" },
            { name: "spec.plan", label: "Provider plan / server type", type: "text", width: "third" },
            { name: "spec.vcpu", label: "vCPU", type: "number", width: "third" }, { name: "spec.ram_mb", label: "RAM (MB)", type: "number", width: "third" }, { name: "spec.disk_gb", label: "Disk (GB)", type: "number", width: "third" },
            { name: "spec.bandwidth_gb", label: "Bandwidth (GB per month)", type: "number", width: "third" },
            { name: "spec.gpu_model_id", label: "GPU model", type: "select", options: (meta.gpu_models ?? []).map((o) => ({ value: o.id, label: o.label })), empty: "None", width: "third" },
            { name: "spec.gpu_count", label: "GPUs per server", type: "number", width: "third" },
            { name: "spec.location", label: "Provider location", type: "text", hint: "e.g. fsn1", width: "third" },
            { name: "spec.node", label: "Proxmox node", type: "text", width: "third" },
            { name: "spec.max_snapshots", label: "Snapshot limit", type: "number", width: "third" }, { name: "spec.max_backups", label: "Backup limit", type: "number", width: "third" },
          ]} />
        </Section>
      ) : null}
    </>
  );
}
