import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { HostingNav } from "@/components/admin/HostingNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import { PANEL_LABEL } from "@/lib/hosting/types";

export const metadata: Metadata = { title: "Hosting packages" };
export const dynamic = "force-dynamic";

type Pkg = { id: string; plan: string | null; panel: string; package_name: string; reseller: boolean; limits: Record<string, number | null>; active: boolean; accounts: number };
const LIMITS: [string, string][] = [["disk_mb", "Disk MB"], ["bandwidth_mb", "Bandwidth MB"], ["databases", "Databases"], ["ftp_accounts", "FTP"], ["email_accounts", "Email"], ["addon_domains", "Addon domains"], ["max_accounts", "Client accounts"]];

export default async function Packages() {
  const me = await requireStaff("services.view");
  const res = await backend<Pkg[]>("/staff/hosting/packages", { auth: "staff" });
  const plans = (res.ok ? res.meta.plans : []) as { id: string; name: string }[];
  const manage = me.permissions.includes("hosting.manage");
  return (
    <>
      <PageHeader title="Hosting packages" description="Which panel package each catalogue plan provisions. Orders for a mapped plan are created on a panel automatically; unmapped plans stay manual tasks for staff. The package must already exist on the panel with this exact name." />
      <HostingNav active="/admin/hosting/packages" />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Table caption="Packages" head={["Plan", "Panel package", "Limits", "Accounts", ""]} empty={res.data.length ? undefined : "No plans are mapped yet."}>
          {res.data.map((p) => (
            <tr key={p.id}><td>{p.plan}{p.reseller ? <Badge tone="info" className="ml-2">Reseller</Badge> : null}</td><td><span className="type-mono-sm">{p.package_name}</span><span className="type-body-sm block text-ink-muted">{PANEL_LABEL[p.panel]}</span></td>
              <td className="type-body-sm">{LIMITS.filter(([k]) => p.limits[k] != null).map(([k, l]) => `${l} ${p.limits[k]}`).join(" · ") || "From the panel package"}</td>
              <td className="tabular-nums">{p.accounts}</td>
              <td>{manage ? <ActionButton area="hosting" path={`packages/${p.id}`} method="PATCH" body={{ active: !p.active }} label={p.active ? "Turn off" : "Turn on"} /> : (p.active ? "On" : "Off")}</td></tr>
          ))}
        </Table>
      )}
      {manage ? (
        <Section title="Map a plan">
          <EntityForm area="hosting" path="packages" method="POST" submitLabel="Save mapping" resetOnSave initial={{ panel: "cpanel" }} fields={[
            { name: "plan_id", label: "Catalogue plan", type: "select", options: plans.map((p) => ({ value: p.id, label: p.name })), required: true, width: "half" },
            { name: "panel", label: "Panel", type: "select", options: [{ value: "cpanel", label: "cPanel" }, { value: "plesk", label: "Plesk" }, { value: "directadmin", label: "DirectAdmin" }], width: "third" },
            { name: "package_name", label: "Package name on the panel", type: "text", required: true, width: "half" },
            { name: "reseller", label: "Reseller account", type: "checkbox", width: "third" },
            ...LIMITS.map(([k, l]) => ({ name: `limit_${k}`, label: l, type: "number" as const, width: "third" as const })),
          ]} />
        </Section>
      ) : null}
    </>
  );
}
