import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { ComputeNav } from "@/components/admin/ComputeNav";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { ADAPTER_LABEL, CREDENTIAL_FIELDS, type StaffAccount } from "@/lib/compute/staff";

export const metadata: Metadata = { title: "Servers and GPUs" };
export const dynamic = "force-dynamic";

const FEATURE_LABEL: Record<string, string> = { create: "Create", start: "Start", stop: "Stop", force_stop: "Force stop", reboot: "Reboot", hard_reboot: "Hard reboot", reinstall: "Reinstall", rescue: "Rescue", resize: "Resize",
  snapshot: "Snapshot", snapshot_delete: "Snapshot delete", snapshot_restore: "Snapshot restore", backup: "Backup", backup_delete: "Backup delete", backup_restore: "Backup restore", auto_backup: "Auto backup", firewall: "Firewall",
  rdns: "Reverse DNS", metrics: "Metrics", console: "Console", ssh_keys: "SSH keys", suspend: "Suspend", terminate: "Terminate", gpu: "GPU", order: "Ordering", info: "Status read-back" };

export default async function ComputeAccounts() {
  const me = await requireStaff("services.view");
  const [res, matrixRes] = await Promise.all([backend<StaffAccount[]>("/staff/compute/accounts", { auth: "staff" }), backend<{ features: string[]; providers: Record<string, Record<string, boolean>> }>("/staff/compute/matrix", { auth: "staff" })]);
  const manage = me.permissions.includes("compute.manage");
  const matrix = matrixRes.ok ? matrixRes.data : null;
  return (
    <>
      <PageHeader title="Servers and GPUs" description="Provider accounts the control plane talks to. An account is used for new servers only after a real connection test has passed. Credentials are encrypted and never shown again." />
      <ComputeNav active="/admin/compute" />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Section title="Provider accounts">
          <Table caption="Provider accounts" head={["Account", "Provider", "Servers", "Last check", "Status", ""]} empty={res.data.length ? undefined : "No provider accounts yet. Add one below."}>
            {res.data.map((a) => (
              <tr key={a.id} data-testid="compute-account">
                <td><span className="type-label">{a.label}</span><span className="type-body-sm block text-ink-muted">{a.endpoint ?? "Provider default address"} · {a.requests_per_minute}/min</span></td>
                <td>{ADAPTER_LABEL[a.adapter] ?? a.adapter}<span className="type-body-sm block text-ink-muted">Credentials set: {a.credentials_set.join(", ") || "none"}</span></td>
                <td className="tabular-nums">{a.servers}{a.gpu ? ` · ${a.gpu} GPU` : ""}</td>
                <td>{a.last_check_ok === null ? "Never" : <Badge tone={a.last_check_ok ? "success" : "danger"}>{a.last_check_ok ? "Passed" : "Failed"}</Badge>}
                  {a.last_health_at ? <span className="type-body-sm block text-ink-muted">{formatDateTime(a.last_health_at)}</span> : null}{a.last_health_message && !a.last_check_ok ? <span className="type-body-sm block text-danger">{a.last_health_message}</span> : null}
                  {a.rate_limited_until ? <span className="type-body-sm block text-warning">Rate limited until {formatDateTime(a.rate_limited_until)}</span> : null}</td>
                <td><Badge tone={a.status === "active" ? "success" : "neutral"} dot>{a.status}</Badge></td>
                <td>{manage ? <span className="flex flex-wrap gap-2"><ActionButton area="compute" path={`accounts/${a.id}/verify`} label="Test connection" variant="secondary" />
                  {a.features.includes("create") || a.features.includes("reinstall") ? <ActionButton area="compute" path={`accounts/${a.id}/sync-images`} label="Sync images" /> : null}
                  <ActionButton area="compute" path={`accounts/${a.id}`} method="PATCH" body={{ status: a.status === "active" ? "disabled" : "active" }} label={a.status === "active" ? "Disable" : "Enable"} confirm={a.status === "active" ? "Disable this account? New orders will stop using it." : undefined} /></span> : null}</td>
              </tr>
            ))}
          </Table>
        </Section>
      )}
      {manage ? (
        <Section title="Add a provider account" description="Proxmox needs an API token with VM.Allocate, VM.Config.*, VM.PowerMgmt, VM.Snapshot, VM.Backup and Datastore.AllocateSpace on the pools it manages. Hetzner Cloud needs a read & write project token. Use a dedicated least-privilege credential for each.">
          <EntityForm area="compute" path="accounts" method="POST" submitLabel="Add account" resetOnSave initial={{ adapter: "proxmox", requests_per_minute: 60, verify_tls: true }} fields={[
            { name: "label", label: "Label", type: "text", required: true, width: "third" },
            { name: "adapter", label: "Provider", type: "select", required: true, options: Object.entries(ADAPTER_LABEL).map(([value, label]) => ({ value, label })), width: "third" },
            { name: "endpoint", label: "API address", type: "text", placeholder: "pve.example.com:8006 (blank for Hetzner)", hint: "Host and port only; HTTPS is always used.", width: "third" },
            { name: "credentials.token_id", label: "Proxmox token id", type: "text", placeholder: "user@pam!name", width: "third" },
            { name: "credentials.token_secret", label: "Proxmox token secret", type: "text", width: "third" },
            { name: "credentials.api_token", label: "API token (Hetzner Cloud, SolusVM)", type: "text", width: "third" },
            { name: "credentials.username", label: "Robot web-service user", type: "text", width: "third" },
            { name: "credentials.password", label: "Robot web-service password", type: "text", width: "third" },
            { name: "credentials.api_key", label: "Virtualizor API key", type: "text", width: "third" },
            { name: "credentials.api_pass", label: "Virtualizor API pass", type: "text", width: "third" },
            { name: "settings.node", label: "Proxmox node", type: "text", placeholder: "pve1", width: "third" },
            { name: "settings.storage", label: "Proxmox storage for clones", type: "text", placeholder: "local-lvm", width: "third" },
            { name: "settings.backup_storage", label: "Proxmox backup storage", type: "text", placeholder: "local", width: "third" },
            { name: "requests_per_minute", label: "Requests per minute", type: "number", hint: "Our own ceiling, kept below the provider's.", width: "third" },
            { name: "verify_tls", label: "Verify the TLS certificate", type: "checkbox", width: "third" },
          ]} />
          <p className="type-body-sm mt-3 text-ink-muted">Credential fields by provider: {Object.entries(CREDENTIAL_FIELDS).map(([k, v]) => `${ADAPTER_LABEL[k]}: ${v}`).join(" · ")}.</p>
        </Section>
      ) : null}
      {matrix ? (
        <Section title="What each integration supports" description="A ✓ means the adapter implements the operation to the provider's documented contract; the operation is offered to customers only where it does. No adapter has been run against a live provider by us: use Test connection on your own account before selling.">
          <Table caption="Provider support matrix" head={["Operation", ...Object.keys(matrix.providers).map((p) => ADAPTER_LABEL[p] ?? p)]}>
            {matrix.features.map((f) => <tr key={f}><td>{FEATURE_LABEL[f] ?? f}</td>{Object.keys(matrix.providers).map((p) => <td key={p}>{matrix.providers[p]?.[f] ? "✓" : <span className="text-ink-subtle">—</span>}</td>)}</tr>)}
          </Table>
        </Section>
      ) : null}
    </>
  );
}
