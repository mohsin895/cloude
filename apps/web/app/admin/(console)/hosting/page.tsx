import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm } from "@/components/admin/EntityForm";
import { HostingNav } from "@/components/admin/HostingNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { PANEL_LABEL } from "@/lib/hosting/types";

export const metadata: Metadata = { title: "Hosting panels" };
export const dynamic = "force-dynamic";

export type AdminServer = {
  id: string; name: string; panel: string; hostname: string; port: number; username: string; verify_tls: boolean; location_id: string | null; shared_ip: string | null;
  nameservers: string[]; max_accounts: number | null; status: string; panel_info: Record<string, unknown> | null; last_checked_at: string | null; last_check_ok: boolean | null;
  last_check_message: string | null; accounts: number; capabilities: Record<string, boolean>; operations_failing: number;
};

const STATUS_TONE: Record<string, "success" | "warning" | "danger" | "neutral"> = { active: "success", pending_test: "warning", maintenance: "warning", disabled: "neutral", error: "danger" };
const FEATURE: Record<string, string> = { provision: "Create", suspend: "Suspend", terminate: "Terminate", change_package: "Package", set_limits: "Limits", password: "Password", sso: "Sign-in link",
  usage: "Usage", databases: "Databases", ftp: "FTP", dns: "DNS", ssl_install: "SSL install", autossl: "Auto SSL", backups: "Backups", reseller: "Reseller" };

export default async function HostingServers() {
  const me = await requireStaff("services.view");
  const res = await backend<AdminServer[]>("/staff/hosting/servers", { auth: "staff" });
  const matrix = (res.ok ? res.meta.capabilities : {}) as Record<string, Record<string, boolean>>;
  return (
    <>
      <PageHeader title="Hosting panels" description="cPanel/WHM, Plesk and DirectAdmin servers. A server is used for new accounts only after a real connection test with its credentials has passed." />
      <HostingNav active="/admin/hosting" />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Section title="Servers">
          <Table caption="Servers" head={["Server", "Panel", "Accounts", "Last test", "Status"]} empty={res.data.length ? undefined : "No panel servers yet. Add one below."}>
            {res.data.map((s) => (
              <tr key={s.id}>
                <td><Link href={`/admin/hosting/servers/${s.id}`} className="type-label text-primary hover:underline">{s.name}</Link><span className="type-body-sm block text-ink-muted">{s.hostname}:{s.port}</span></td>
                <td>{PANEL_LABEL[s.panel]}{s.panel_info?.version ? <span className="type-body-sm block text-ink-muted">{String(s.panel_info.version)}</span> : null}</td>
                <td className="tabular-nums">{s.accounts}{s.max_accounts ? ` / ${s.max_accounts}` : ""}{s.operations_failing ? <Badge tone="danger" className="ml-2">{s.operations_failing} failing</Badge> : null}</td>
                <td>{s.last_checked_at ? <><Badge tone={s.last_check_ok ? "success" : "danger"}>{s.last_check_ok ? "Passed" : "Failed"}</Badge><span className="type-body-sm block text-ink-muted">{formatDateTime(s.last_checked_at)}</span></> : "Never"}</td>
                <td><Badge tone={STATUS_TONE[s.status] ?? "neutral"} dot>{s.status.replace("_", " ")}</Badge></td>
              </tr>
            ))}
          </Table>
        </Section>
      )}
      <Section title="What each adapter does" description="Features an adapter does not support are hidden from customers on that panel. All three are built to the panels’ documented APIs and tested against those formats; run the connection test on your own server before going live.">
        <Table caption="Adapter features" head={["Feature", "cPanel", "Plesk", "DirectAdmin"]}>
          {Object.keys(FEATURE).map((f) => <tr key={f}><td>{FEATURE[f]}</td>{["cpanel", "plesk", "directadmin"].map((p) => <td key={p}>{matrix[p]?.[f] ? "✓" : <span className="text-ink-subtle">—</span>}</td>)}</tr>)}
        </Table>
      </Section>
      {me.permissions.includes("hosting.manage") ? (
        <Section title="Add a server" description="The credentials are encrypted and never shown again. cPanel: a WHM API token for root or a reseller. Plesk: an API key (plesk bin secret_key -c). DirectAdmin: an admin login key.">
          <EntityForm area="hosting" path="servers" method="POST" submitLabel="Add and test" resetOnSave initial={{ panel: "cpanel", username: "root" }} fields={[
            { name: "name", label: "Name", type: "text", required: true, width: "third" },
            { name: "panel", label: "Panel", type: "select", options: [{ value: "cpanel", label: "cPanel / WHM" }, { value: "plesk", label: "Plesk" }, { value: "directadmin", label: "DirectAdmin" }], width: "third" },
            { name: "hostname", label: "Hostname", type: "text", required: true, placeholder: "server1.example.com", width: "third" },
            { name: "port", label: "Port (blank = panel default)", type: "number", width: "third" },
            { name: "username", label: "API user", type: "text", required: true, width: "third" },
            { name: "credentials", label: "API token / key", type: "text", required: true, width: "third" },
            { name: "shared_ip", label: "Shared IP for new accounts", type: "text", width: "third" },
            { name: "max_accounts", label: "Maximum accounts", type: "number", width: "third" },
            { name: "nameservers", label: "Nameservers (comma-separated)", type: "list", width: "third" },
          ]} />
        </Section>
      ) : null}
    </>
  );
}
