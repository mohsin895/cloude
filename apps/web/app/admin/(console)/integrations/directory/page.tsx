import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { Provider } from "@/lib/integrations/types";
import { CustomProviderForm } from "../IntegrationForms";
import { IntegrationsNav } from "../IntegrationsNav";

export const metadata: Metadata = { title: "Provider directory" };
export const dynamic = "force-dynamic";

export default async function Directory({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("integrations.view");
  const q = await searchParams;
  const qs = new URLSearchParams(Object.entries({ category: q.category, search: q.search }).filter(([, v]) => v) as [string, string][]).toString();
  const r = await backend<Provider[]>(`/staff/integrations/providers${qs ? `?${qs}` : ""}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const cats = ((r.meta as { categories?: Record<string, string> } | undefined)?.categories) ?? {};
  return (
    <>
      <PageHeader title="Provider directory" description="Definitions of the services Nelsis Cloud can connect to: how each authenticates, which API versions exist, how to check its health and what it can do. These were written from public documentation and have not been verified against your accounts: test a connection before relying on it." />
      <IntegrationsNav current="/directory" />
      <form action="/admin/integrations/directory" className="mb-4 flex flex-wrap items-end gap-3">
        <label className="type-body-sm flex flex-col gap-1">Category<select name="category" defaultValue={q.category ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{Object.entries(cats).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">Search<input name="search" defaultValue={q.search ?? ""} className="h-10 w-56 rounded-md border border-line bg-surface px-3" /></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
      </form>
      <Table caption="Providers" head={["Provider", "Category", "Authentication", "API version", "State", "Connections", ""]} empty={r.data.length ? undefined : "No providers match."}>
        {r.data.map((p) => (
          <tr key={p.slug}>
            <td><Link className="text-primary hover:underline" href={`/admin/integrations/directory/${p.slug}`}>{p.name}</Link>{p.is_custom ? <span className="type-body-sm ml-2 text-ink-muted">custom</span> : null}</td>
            <td>{p.category_label}</td>
            <td className="type-body-sm">{p.auth_style}</td>
            <td className="type-mono-sm">{p.default_version ?? "—"}</td>
            <td>{p.linked ? <span className="type-body-sm text-ink-muted">Managed in {p.linked.module}</span> : <Status value={p.enabled ? "active" : "disabled"} />}</td>
            <td className="tabular-nums">{p.linked ? (p.native_status?.configured ?? 0) : p.connections}</td>
            <td>{p.linked ? <Link className="type-label text-primary hover:underline" href={p.linked.path}>Open module</Link> : null}</td>
          </tr>
        ))}
      </Table>
      {me.permissions.includes("integrations.manage") ? <Section title="Add a custom provider" description="For a service that is not listed. It is stored as a definition only; create a connection afterwards to add credentials."><CustomProviderForm /></Section> : null}
    </>
  );
}
