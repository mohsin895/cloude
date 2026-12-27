import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { ComputeNav } from "@/components/admin/ComputeNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { GpuDevice, GpuModel, GpuStock, StaffAccount } from "@/lib/compute/staff";

export const metadata: Metadata = { title: "GPU inventory" };
export const dynamic = "force-dynamic";

export default async function Gpu() {
  const me = await requireStaff("services.view");
  const [stock, devices, models, acc] = await Promise.all([
    backend<GpuStock[]>("/staff/compute/gpu/inventory", { auth: "staff" }), backend<GpuDevice[]>("/staff/compute/gpu/devices", { auth: "staff" }),
    backend<GpuModel[]>("/staff/compute/gpu/models", { auth: "staff" }), backend<StaffAccount[]>("/staff/compute/accounts", { auth: "staff" })]);
  const manage = me.permissions.includes("compute.manage");
  const proxmox = acc.ok ? acc.data.filter((a) => a.features.includes("gpu")) : [];
  return (
    <>
      <PageHeader title="GPU inventory" description="Physical GPUs the control plane can attach to servers. A device belongs to one server at a time; allocation is a locked database step, so two orders can never take the same card." />
      <ComputeNav active="/admin/compute/gpu" />
      <Section title="Stock by model">
        {stock.ok ? <Table caption="GPU stock" head={["Model", "Memory", "Free", "Allocated", "Maintenance"]} empty="No GPUs registered.">
          {stock.data.map((g) => <tr key={g.model_id}><td>{g.vendor} {g.model}</td><td>{g.vram_gb} GB</td><td className="tabular-nums">{String(g.free)}</td><td className="tabular-nums">{String(g.allocated)}</td><td className="tabular-nums">{String(g.maintenance)}</td></tr>)}
        </Table> : <p className="text-danger">{stock.problem.detail}</p>}
      </Section>
      <Section title="Devices">
        {devices.ok ? <Table caption="GPU devices" head={["Model", "Node", "Device", "Status", "Server", ""]} empty="No devices.">
          {devices.data.map((d) => (
            <tr key={d.id} data-testid="gpu-device"><td>{d.vendor} {d.model} ({d.memory_gb} GB)</td><td>{d.node}</td><td className="type-mono-sm">{d.device_ref}</td>
              <td><Badge tone={d.status === "free" ? "success" : d.status === "allocated" ? "info" : "neutral"} dot>{d.status}</Badge></td>
              <td>{d.server_id ? <Link href={`/admin/compute/servers/${d.server_id}`} className="underline">{d.hostname}</Link> : "—"}</td>
              <td>{manage && d.status !== "allocated" ? <ActionButton area="compute" path={`gpu/devices/${d.id}`} method="PATCH" body={{ status: d.status === "free" ? "maintenance" : d.status === "retired" ? "retired" : "free" }} label={d.status === "free" ? "Maintenance" : "Return to stock"} /> : null}</td></tr>
          ))}
        </Table> : <p className="text-danger">{devices.problem.detail}</p>}
      </Section>
      {manage ? (
        <div className="grid gap-6 lg:grid-cols-2">
          <Section title="Add a GPU model"><EntityForm area="compute" path="gpu/models" method="POST" submitLabel="Save model" resetOnSave initial={{}} fields={[
            { name: "slug", label: "Slug", type: "text", required: true, placeholder: "nvidia-l4", width: "half" }, { name: "vendor", label: "Vendor", type: "text", required: true, width: "half" },
            { name: "name", label: "Model name", type: "text", required: true, width: "half" }, { name: "memory_gb", label: "VRAM (GB)", type: "number", required: true, width: "half" }]} /></Section>
          <Section title="Register a device" description="Proxmox: a PCI mapping name or address such as 0000:01:00.0, on the node it is installed in."><EntityForm area="compute" path="gpu/devices" method="POST" submitLabel="Register device" resetOnSave initial={{}} fields={[
            { name: "provider_account_id", label: "Proxmox account", type: "select", required: true, options: proxmox.map((a) => ({ value: a.id, label: a.label })), width: "half" },
            { name: "gpu_model_id", label: "Model", type: "select", required: true, options: models.ok ? models.data.map((m) => ({ value: m.id, label: `${m.name} (${m.memory_gb} GB)` })) : [], width: "half" },
            { name: "node", label: "Node", type: "text", required: true, width: "half" }, { name: "device_ref", label: "Device reference", type: "text", required: true, width: "half" }]} /></Section>
        </div>
      ) : null}
    </>
  );
}
