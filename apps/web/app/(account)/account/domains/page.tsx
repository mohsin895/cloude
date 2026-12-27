import type { Metadata } from "next";
import Link from "next/link";
import { EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Denied, Pager, Toolbar, Unavailable } from "@/components/portal/Bits";
import { getActiveOrg, params, portal } from "@/lib/portal/org";
import type { DomainRow, Pagination } from "@/lib/portal/types";
import { DomainsBulk } from "./DomainsBulk";

export const metadata: Metadata = { title: "Domain portfolio" };
const BASE = "/account/domains";

export default async function DomainsPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("services.view")) return <><PageHeader title="Domain portfolio" /><Denied what="domains" /></>;
  const current = params(await searchParams, ["search", "status", "tld", "expiring_within", "auto_renew", "sort", "page"]);
  const res = await portal<DomainRow[]>(active.org.id, "domains", { query: { ...current, per_page: 25 } });
  if (!res.ok) return <><PageHeader title="Domain portfolio" /><Unavailable detail={res.problem.detail} /></>;
  const tlds = (res.meta.tlds ?? []) as string[];

  return (
    <>
      <PageHeader title="Domain portfolio" description="Registration status, expiry dates and renewal settings for every domain in this organisation." action={<Link href="/domains" className="type-label inline-flex h-10 items-center rounded-md bg-primary px-4 text-primary-ink hover:opacity-90">Register a domain</Link>} />
      <Toolbar base={BASE} current={current} search="Search domains" exportResource="domains" filters={[
        { name: "status", label: "Status", options: ["active", "expiring", "expired", "redemption", "pending_registration", "pending_transfer_in"].map((v) => ({ value: v, label: v.replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase()) })) },
        { name: "expiring_within", label: "Expiring", options: [["30", "Within 30 days"], ["60", "Within 60 days"], ["90", "Within 90 days"]].map(([value, label]) => ({ value: value!, label: label! })) },
        ...(tlds.length > 1 ? [{ name: "tld", label: "Extension", options: tlds.map((t) => ({ value: t, label: t })) }] : []),
        { name: "auto_renew", label: "Auto-renew", options: [{ value: "1", label: "On" }, { value: "0", label: "Off" }] },
      ]} />
      {res.data.length === 0
        ? <EmptyState icon={<Icon name="domain" />} title={Object.keys(current).length ? "No domains match these filters" : "No domains yet"} description="Registered and transferred domains appear here." />
        : <DomainsBulk rows={res.data} canManage={active.can("domains.manage")} base={BASE} />}
      <Pager base={BASE} current={current} pagination={res.meta.pagination as Pagination | undefined} />
    </>
  );
}
