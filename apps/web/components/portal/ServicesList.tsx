import Link from "next/link";
import { EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Denied, Pager, SortHeader, Status, Table, Toolbar, Unavailable } from "@/components/portal/Bits";
import { formatDate } from "@/lib/auth/format";
import { CYCLE_LABEL, megabytes, money, TYPE_LABEL } from "@/lib/portal/format";
import { getActiveOrg, params, portal } from "@/lib/portal/org";
import type { Pagination, ServiceRow } from "@/lib/portal/types";

const SERVER = ["vps", "vds", "gpu", "dedicated"];
const ICON: Record<string, Parameters<typeof Icon>[0]["name"]> = { hosting: "hosting", vps: "vps", vds: "vds", gpu: "gpu", dedicated: "dedicated", ssl: "ssl", backup: "backup", email: "email", domain: "domain" };

/** Services list shared by My services and each per-type section. `type` fixes the filter. */
export async function ServicesList({ base, title, description, type, sp }: {
  base: string; title: string; description: string; type?: string; sp: Record<string, string | string[] | undefined>;
}) {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("services.view")) return <><PageHeader title={title} /><Denied what="services" /></>;
  const current = params(sp, ["search", "status", "type", "location", "sort", "page", "include_terminated"]);
  const effectiveType = type ?? current.type;
  const res = await portal<ServiceRow[]>(active.org.id, "services", {
    query: { search: current.search, status: current.status ? [current.status] : undefined, type: effectiveType, sort: current.sort, page: current.page, include_terminated: current.include_terminated ? 1 : undefined, per_page: 20 },
  });
  if (!res.ok) return <><PageHeader title={title} /><Unavailable detail={res.problem.detail} /></>;
  const rows = res.data;
  const counts = (res.meta.counts ?? {}) as Record<string, number>;
  const server = effectiveType ? SERVER.includes(effectiveType) : false;
  const s = (label: string, field: string) => <SortHeader label={label} field={field} base={base} current={current} />;

  return (
    <>
      <PageHeader title={title} description={description} action={<Link href="/pricing" className="type-label inline-flex h-10 items-center rounded-md bg-primary px-4 text-primary-ink hover:opacity-90">Order a service</Link>} />
      {!type && Object.keys(counts).length ? (
        <nav aria-label="Service types" className="mb-4 flex flex-wrap gap-2">
          <Link href={base} aria-current={!current.type ? "page" : undefined} className="type-label rounded-full border border-line px-3 py-1 text-ink-muted aria-[current=page]:border-primary aria-[current=page]:text-ink">All</Link>
          {Object.entries(counts).map(([t, n]) => (
            <Link key={t} href={`${base}?type=${t}`} aria-current={current.type === t ? "page" : undefined}
              className="type-label rounded-full border border-line px-3 py-1 text-ink-muted aria-[current=page]:border-primary aria-[current=page]:text-ink">{TYPE_LABEL[t] ?? t} <span className="tabular-nums">{n}</span></Link>
          ))}
        </nav>
      ) : null}
      <Toolbar base={base} current={current} search={server ? "Search name, hostname or IP" : "Search services"} exportResource="services" hidden={type ? { type } : {}}
        filters={[
          { name: "status", label: "Status", options: ["active", "pending", "provisioning", "suspended", "failed"].map((v) => ({ value: v, label: v[0]!.toUpperCase() + v.slice(1) })) },
        ]} />
      <Table caption={title} head={server
        ? [s("Name", "name"), "Status", "Plan", "Resources", "IP address", "Location", s("Next due", "next_due_at")]
        : [s("Name", "name"), "Status", "Type", "Plan", "Billing", s("Next due", "next_due_at"), s("Since", "created_at")]}
        empty={<EmptyState icon={<Icon name={ICON[effectiveType ?? ""] ?? "services"} />} title={current.search || current.status ? "No services match these filters" : `No ${effectiveType ? TYPE_LABEL[effectiveType]?.toLowerCase() : "services"} yet`} description={current.search || current.status ? "Try a different search or reset the filters." : "When you order a service it appears here as soon as it is set up."} />}>
        {rows.map((r) => (
          <tr key={r.id}>
            <td>
              <Link href={`/account/service/${r.id}`} className="type-label text-ink hover:underline">{r.name}</Link>
              {r.hostname || r.domain ? <p className="type-body-sm text-ink-muted">{r.hostname ?? r.domain}</p> : null}
            </td>
            <td><div className="flex flex-wrap gap-1">{server && r.status === "active" && r.power_state ? <Status value={r.power_state} /> : <Status value={r.status} />}{r.cancel_requested_at ? <Status value="cancelled" dot={false} /> : null}</div></td>
            {server ? (
              <>
                <td>{r.plan.name}</td>
                <td className="whitespace-nowrap">{r.resources ? `${r.resources.vcpu} vCPU · ${megabytes(r.resources.ram_mb)} · ${r.resources.disk_gb} GB` : "—"}</td>
                <td className="type-mono-sm">{r.primary_ip ?? "—"}</td>
                <td>{r.location ? `${r.location.city}, ${r.location.country_code}` : "—"}</td>
                <td className="whitespace-nowrap">{formatDate(r.billing?.next_due_at)}</td>
              </>
            ) : (
              <>
                <td>{TYPE_LABEL[r.type] ?? r.type}</td>
                <td>{r.plan.name}</td>
                <td className="whitespace-nowrap">{r.billing ? `${money(r.billing.amount_minor, r.billing.currency)} · ${CYCLE_LABEL[r.billing.cycle] ?? r.billing.cycle}` : "—"}</td>
                <td className="whitespace-nowrap">{formatDate(r.billing?.next_due_at)}</td>
                <td className="whitespace-nowrap">{formatDate(r.created_at)}</td>
              </>
            )}
          </tr>
        ))}
      </Table>
      <Pager base={base} current={current} pagination={res.meta.pagination as Pagination | undefined} />
    </>
  );
}
