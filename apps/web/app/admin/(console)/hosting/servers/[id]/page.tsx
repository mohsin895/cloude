import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { WebhookSecret } from "@/components/admin/HostingParts";
import { HostingNav } from "@/components/admin/HostingNav";
import { Back, KeyValues } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { PANEL_LABEL } from "@/lib/hosting/types";
import type { AdminServer } from "../../page";

export const metadata: Metadata = { title: "Panel server" };
export const dynamic = "force-dynamic";

export default async function ServerPage({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("services.view");
  const { id } = await params;
  const res = await backend<AdminServer[]>("/staff/hosting/servers", { auth: "staff" });
  const s = res.ok ? res.data.find((x) => x.id === id) : undefined;
  if (!s) notFound();
  const manage = me.permissions.includes("hosting.manage");
  return (
    <>
      <Back href="/admin/hosting" label="Servers" />
      <PageHeader title={s.name} description={`${PANEL_LABEL[s.panel]} · ${s.hostname}:${s.port}`} />
      <HostingNav active="/admin/hosting" />
      <div className="grid gap-6 lg:grid-cols-2">
        <Section title="Connection" action={manage ? <ActionButton area="hosting" path={`servers/${s.id}/test`} label="Test connection" variant="secondary" /> : null}>
          <KeyValues items={[
            ["Status", <Badge key="s" tone={s.status === "active" ? "success" : s.status === "error" ? "danger" : "warning"} dot>{s.status.replace("_", " ")}</Badge>],
            ["Last test", s.last_checked_at ? `${s.last_check_ok ? "Passed" : "Failed"} · ${formatDateTime(s.last_checked_at)}` : "Never"],
            ["Result", <span key="m" data-testid="test-message">{s.last_check_message ?? "—"}</span>],
            ["API user", s.username], ["TLS verification", s.verify_tls ? "On" : "Off"], ["Shared IP", s.shared_ip ?? "—"], ["Nameservers", s.nameservers.join(", ") || "—"],
            ["Accounts", `${s.accounts}${s.max_accounts ? ` of ${s.max_accounts}` : ""}`],
          ]} />
          {manage ? (
            <div className="mt-4 flex flex-wrap gap-2">
              {s.status !== "active" ? <ActionButton area="hosting" path={`servers/${s.id}/status`} body={{ status: "active" }} label="Use for new accounts" variant="primary" /> : null}
              {s.status === "active" ? <ActionButton area="hosting" path={`servers/${s.id}/status`} body={{ status: "maintenance" }} label="Pause new accounts" /> : null}
              {s.status !== "disabled" ? <ActionButton area="hosting" path={`servers/${s.id}/status`} body={{ status: "disabled" }} label="Disable" confirm="Disable this server? No changes will be sent to it until it is enabled again." /> : null}
            </div>
          ) : null}
        </Section>
        {manage ? (
          <Section title="Change settings" description="Leave the token blank to keep the stored one. Changing connection details re-runs the test and takes the server out of use until it passes.">
            <EntityForm area="hosting" path={`servers/${s.id}`} method="PATCH" initial={{ name: s.name, hostname: s.hostname, port: s.port, username: s.username, shared_ip: s.shared_ip ?? "", max_accounts: s.max_accounts ?? "", nameservers: s.nameservers.join(", ") }} fields={[
              { name: "name", label: "Name", type: "text", width: "half" }, { name: "hostname", label: "Hostname", type: "text", width: "half" },
              { name: "port", label: "Port", type: "number", width: "third" }, { name: "username", label: "API user", type: "text", width: "third" },
              { name: "credentials", label: "New API token / key", type: "text", width: "third" }, { name: "shared_ip", label: "Shared IP", type: "text", width: "half" },
              { name: "max_accounts", label: "Maximum accounts", type: "number", width: "half" }, { name: "nameservers", label: "Nameservers", type: "list", width: "full" },
            ]} />
          </Section>
        ) : null}
      </div>
      {manage ? (
        <Section title="Webhooks from this server" description="Install the hook script from docs/hosting/hooks on the server with this URL and secret. Notifications are signed; each one makes us re-read the account from the panel.">
          <WebhookSecret server={s.id} />
        </Section>
      ) : null}
    </>
  );
}
