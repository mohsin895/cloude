import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Back, Denied, Status, Table, Toolbar, Unavailable } from "@/components/portal/Bits";
import { getActiveOrg, params, portal } from "@/lib/portal/org";
import type { DnsRecords } from "@/lib/portal/types";
import { RecordForm, RecordRowActions } from "./DnsForms";

export const metadata: Metadata = { title: "DNS zone" };

export default async function ZonePage({ params: p, searchParams }: { params: Promise<{ zone: string }>; searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const { zone } = await p;
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("services.view")) return <Denied what="DNS" />;
  const current = params(await searchParams, ["type", "search"]);
  const res = await portal<DnsRecords>(active.org.id, `dns/zones/${zone}/records`, { query: current });
  if (!res.ok) { if (res.status === 404) notFound(); return <Unavailable detail={res.problem.detail} />; }
  const { zone: z, records, can_manage } = res.data;
  const base = `/account/dns/${zone}`;
  const show = (name: string) => (name === "@" ? z.name : `${name}.${z.name}`);
  return (
    <>
      <Back href="/account/dns" label="DNS management" />
      <PageHeader title={z.name} description={<span className="inline-flex items-center gap-2"><Status value={z.status} />{records.length} record{records.length === 1 ? "" : "s"}</span>} />
      {z.status === "pending" ? <Notice tone="info" className="mb-6">Records are saved and will be published once the zone is active on our name servers. Changes can take up to the record’s TTL to reach resolvers.</Notice> : null}
      <Toolbar base={base} current={current} search="Search names or values" filters={[{ name: "type", label: "Type", options: ["A", "AAAA", "CNAME", "MX", "TXT", "NS", "SRV", "CAA"].map((t) => ({ value: t, label: t })) }]} />
      <Table caption="DNS records" head={["Type", "Name", "Value", "TTL", "Priority", ...(can_manage ? [""] : [])]}>
        {records.map((r) => (
          <tr key={r.id}>
            <td><span className="type-mono-sm rounded-sm bg-surface-sunken px-1.5 py-0.5">{r.type}</span></td>
            <td className="type-mono-sm break-all" title={show(r.name)}>{r.name}</td>
            <td className="type-mono-sm max-w-[28rem] break-all">{r.content}</td>
            <td className="tabular-nums">{r.ttl}</td>
            <td className="tabular-nums">{r.priority ?? "—"}</td>
            {can_manage ? <td><RecordRowActions zone={zone} zoneName={z.name} record={r} /></td> : null}
          </tr>
        ))}
      </Table>
      {can_manage ? <div className="mt-8"><Section title="Add a record"><RecordForm zone={zone} zoneName={z.name} /></Section></div> : <p className="type-body-sm mt-4 text-ink-muted">Your role can view DNS records but not change them.</p>}
    </>
  );
}
