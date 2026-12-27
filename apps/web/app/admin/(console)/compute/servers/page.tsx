import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm } from "@/components/admin/EntityForm";
import { ComputeNav } from "@/components/admin/ComputeNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { StaffAccount, StaffServer } from "@/lib/compute/staff";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Servers" };
export const dynamic = "force-dynamic";

export default async function Servers({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("services.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, q: q.q }).filter((e): e is [string, string] => Boolean(e[1])));
  const [res, acc] = await Promise.all([backend<StaffServer[]>(`/staff/compute/servers?${query}`, { auth: "staff" }), backend<StaffAccount[]>("/staff/compute/accounts", { auth: "staff" })]);
  const counts = (res.ok ? res.meta.counts : {}) as Record<string, number>;
  const manage = me.permissions.includes("compute.manage");
  return (
    <>
      <PageHeader title="Servers" description="Every server this control plane manages. Status changes only after the provider confirms them." />
      <ComputeNav active="/admin/compute/servers" />
      <p className="type-body-sm mb-4 flex flex-wrap gap-3">
        <Link href="/admin/compute/servers" className={!q.status ? "font-semibold text-ink" : "text-primary underline"}>All</Link>
        {Object.entries(counts).map(([s, n]) => <Link key={s} href={`/admin/compute/servers?status=${s}`} className={q.status === s ? "font-semibold text-ink" : "text-primary underline"}>{s} ({n})</Link>)}
      </p>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Servers" head={["Server", "Type", "Status", "Resources", "Address", "Created"]} empty={res.data.length ? undefined : "No managed servers."}>
            {res.data.map((s) => (
              <tr key={s.id} data-testid="compute-server"><td><Link href={`/admin/compute/servers/${s.id}`} className="type-label text-primary hover:underline">{s.hostname}</Link></td><td>{s.kind.toUpperCase()}</td>
                <td><Status value={s.status} />{s.open_operation ? <span className="type-body-sm block text-ink-muted">{s.open_operation.label}…</span> : null}</td>
                <td className="type-body-sm">{s.vcpu} vCPU · {s.ram_mb} MB · {s.disk_gb} GB{s.gpu.length ? ` · ${s.gpu.map((g) => `${g.count}× ${g.model}`).join(", ")}` : ""}</td>
                <td className="type-mono-sm">{s.ip_addresses.find((i) => i.primary)?.address ?? "—"}</td><td>{formatDateTime(s.created_at)}</td></tr>
            ))}
          </Table>
          <Pager base="/admin/compute/servers" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
      {manage ? (
        <Section title="Link an existing server" description="Attach a server that already exists at the provider (for example a dedicated server ordered by hand) to a customer's service. We read it back from the provider first and refuse if it is not found there.">
          <EntityForm area="compute" path="servers/link" method="POST" submitLabel="Verify and link" resetOnSave initial={{ kind: "dedicated" }} fields={[
            { name: "service_id", label: "Service id", type: "text", required: true, width: "third" },
            { name: "provider_account_id", label: "Provider account", type: "select", required: true, options: acc.ok ? acc.data.map((a) => ({ value: a.id, label: a.label })) : [], width: "third" },
            { name: "provider_ref", label: "Provider reference", type: "text", required: true, hint: "Server id, number or VMID", width: "third" },
            { name: "provider_node", label: "Node (Proxmox)", type: "text", width: "third" },
            { name: "hostname", label: "Hostname", type: "text", required: true, width: "third" },
            { name: "kind", label: "Type", type: "select", required: true, options: ["vps", "vds", "gpu", "dedicated"].map((v) => ({ value: v, label: v.toUpperCase() })), width: "third" },
            { name: "vcpu", label: "vCPU", type: "number", required: true, width: "third" }, { name: "ram_mb", label: "RAM (MB)", type: "number", required: true, width: "third" }, { name: "disk_gb", label: "Disk (GB)", type: "number", required: true, width: "third" },
          ]} />
        </Section>
      ) : null}
    </>
  );
}
