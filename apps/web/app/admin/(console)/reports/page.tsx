import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Reports" };
export const dynamic = "force-dynamic";
type Report = { key: string; label: string; group: string; description: string; columns: { key: string; label: string }[] };
type Exp = { id: string; report: string; format: string; row_count: number; created_at: string };

export default async function Reports() {
  await requireStaff("analytics.view");
  const r = await backend<{ reports: Report[]; can_export: boolean; recent_exports: Exp[] }>("/staff/mgmt/reports", { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const groups = [...new Set(r.data.reports.map((x) => x.group))];
  return (
    <>
      <PageHeader title="Reports" description={r.data.can_export ? "Filter on screen, then export the same view as CSV. Every export is logged with who ran it and how many rows it held." : "You can view reports on screen. Exporting needs the “reports.export” permission."} action={<Link href="/admin/billing/exports" className="type-label text-primary hover:underline">Accounting exports</Link>} />
      {groups.map((g) => (
        <Section key={g} title={g}>
          <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            {r.data.reports.filter((x) => x.group === g).map((x) => (
              <li key={x.key}><Link href={`/admin/reports/${x.key}`} className="block h-full rounded-lg border border-line p-4 hover:border-primary"><span className="type-label block text-ink">{x.label}</span><span className="type-body-sm block text-ink-muted">{x.description}</span></Link></li>
            ))}
          </ul>
        </Section>
      ))}
      {r.data.can_export ? (
        <Section title="Recent exports">
          <Table caption="Recent exports" head={["When", "Report", "Format", "Rows"]} empty={r.data.recent_exports.length ? undefined : "Nothing exported yet."}>
            {r.data.recent_exports.map((e) => <tr key={e.id}><td className="whitespace-nowrap">{formatDateTime(e.created_at)}</td><td>{e.report}</td><td>{e.format.toUpperCase()}</td><td className="tabular-nums">{e.row_count}</td></tr>)}
          </Table>
        </Section>
      ) : null}
    </>
  );
}
