import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm } from "@/components/admin/EntityForm";
import { HostingNav } from "@/components/admin/HostingNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { PANEL_LABEL, type HostingAccount } from "@/lib/hosting/types";
import type { Pagination } from "@/lib/portal/types";
import type { AdminServer } from "../page";

export const metadata: Metadata = { title: "Hosting accounts" };
export const dynamic = "force-dynamic";

export default async function Accounts({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("services.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, q: q.q, server: q.server }).filter((e): e is [string, string] => Boolean(e[1])));
  const [res, servers] = await Promise.all([backend<HostingAccount[]>(`/staff/hosting/accounts?${query}`, { auth: "staff" }), backend<AdminServer[]>("/staff/hosting/servers", { auth: "staff" })]);
  return (
    <>
      <PageHeader title="Hosting accounts" description="Accounts on panel servers. Status is what the panel last confirmed." />
      <HostingNav active="/admin/hosting/accounts" />
      <form className="mb-4 flex flex-wrap items-end gap-3" action="/admin/hosting/accounts">
        <label className="type-body-sm flex flex-col gap-1">Search<input name="q" defaultValue={q.q ?? ""} placeholder="Domain or username" className="h-10 w-64 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">Status<select name="status" defaultValue={q.status ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{["provisioning", "active", "suspended", "failed", "terminated", "pending"].map((s) => <option key={s}>{s}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">Server<select name="server" defaultValue={q.server ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{(servers.ok ? servers.data : []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
      </form>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Hosting accounts" head={["Domain", "Customer", "Server", "Package", "Status"]} empty={res.data.length ? undefined : "No accounts match."}>
            {res.data.map((a) => (
              <tr key={a.id}><td><Link href={`/admin/hosting/accounts/${a.id}`} className="type-label text-primary hover:underline">{a.primary_domain}</Link><span className="type-mono-sm block text-ink-muted">{a.username}</span></td>
                <td>{typeof a.organization === "string" ? a.organization : a.organization?.name}</td><td>{a.server?.name}<span className="type-body-sm block text-ink-muted">{a.panel ? PANEL_LABEL[a.panel] : ""}</span></td>
                <td>{a.package}</td><td><Status value={a.status} />{a.status_message ? <span className="type-body-sm block text-danger">{a.status_message}</span> : null}{a.panel_confirmed_at ? <span className="type-body-sm block text-ink-muted">Confirmed {formatDateTime(a.panel_confirmed_at)}</span> : null}</td></tr>
            ))}
          </Table>
          <Pager base="/admin/hosting/accounts" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
      {me.permissions.includes("hosting.manage") ? (
        <Section title="Link an existing panel account" description="For accounts that already exist on a panel: attach one to a customer’s service. We check it at the panel before it is shown as active.">
          <EntityForm area="hosting" path="accounts/link" method="POST" submitLabel="Link and check" resetOnSave fields={[
            { name: "service_id", label: "Service id", type: "text", required: true, width: "half" },
            { name: "hosting_server_id", label: "Server", type: "select", options: (servers.ok ? servers.data : []).map((s) => ({ value: s.id, label: s.name })), required: true, width: "half" },
            { name: "username", label: "Panel username", type: "text", required: true, width: "third" },
            { name: "domain", label: "Primary domain", type: "text", required: true, width: "third" },
            { name: "panel_ref", label: "Plesk ids (client:N;domain:N)", type: "text", width: "third" },
          ]} />
        </Section>
      ) : null}
    </>
  );
}
