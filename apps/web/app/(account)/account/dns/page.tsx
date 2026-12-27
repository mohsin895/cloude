import type { Metadata } from "next";
import Link from "next/link";
import { EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Denied, Status, Table, Unavailable } from "@/components/portal/Bits";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { DnsZone } from "@/lib/portal/types";

export const metadata: Metadata = { title: "DNS management" };

export default async function DnsPage() {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("services.view")) return <><PageHeader title="DNS management" /><Denied what="DNS" /></>;
  const res = await portal<DnsZone[]>(active.org.id, "dns/zones");
  if (!res.ok) return <><PageHeader title="DNS management" /><Unavailable detail={res.problem.detail} /></>;
  return (
    <>
      <PageHeader title="DNS management" description="DNS zones hosted on NELSIS CLOUD name servers. Open a zone to add or change records." />
      <Table caption="DNS zones" head={["Zone", "Status", "Records"]} empty={<EmptyState icon={<Icon name="cloud" />} title="No DNS zones yet" description="A zone is created when a domain uses our name servers." />}>
        {res.data.map((z) => (
          <tr key={z.id}><td><Link href={`/account/dns/${z.id}`} className="type-label text-ink hover:underline">{z.name}</Link></td><td><Status value={z.status} /></td><td className="tabular-nums">{z.record_count}</td></tr>
        ))}
      </Table>
    </>
  );
}
