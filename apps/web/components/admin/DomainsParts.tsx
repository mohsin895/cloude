"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button, Checkbox } from "@nelsis/ui";
import { staffMutate } from "@/app/admin/(console)/catalog/actions";
import type { Registrar, StaffTld } from "@/lib/domains/staff";

/** Issues a new webhook secret and shows the URL once. The secret cannot be read again; rotating it replaces the old URL. */
export function WebhookUrl({ accountId, configured }: { accountId: string; configured: boolean }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  const [url, setUrl] = React.useState<string | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  return (
    <div className="flex flex-col gap-2">
      <Button type="button" size="sm" variant="secondary" loading={pending} onClick={() => {
        if (configured && !window.confirm("Create a new webhook URL? The old one stops working.")) return;
        start(async () => {
          const r = await staffMutate("domains", `registrars/${accountId}/webhook-secret`, "POST");
          if (r.status === "ok") { setUrl(String((r.data as { url?: string })?.url ?? "")); setError(null); router.refresh(); } else setError(r.message ?? "Failed.");
        });
      }}>{configured ? "Rotate webhook URL" : "Create webhook URL"}</Button>
      {url ? <div role="status" className="rounded-md border border-line bg-surface-sunken p-2"><p className="type-body-sm text-ink-muted">Register this HTTPS URL in the registrar’s webhook settings. It is shown once.</p><code className="type-mono-sm break-all">{url}</code></div> : null}
      {error ? <span role="alert" className="type-body-sm text-danger">{error}</span> : null}
    </div>
  );
}

/** One extension: which registrar account handles it, and what that registrar supports for it. Saved only when the staff member clicks Save. */
export function TldRow({ tld, registrars, canEdit }: { tld: StaffTld; registrars: Registrar[]; canEdit: boolean }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  const [v, setV] = React.useState({ registrar_account_id: tld.registrar_account_id ?? "", manual: tld.manual, dnssec_supported: tld.dnssec_supported, lock_supported: tld.lock_supported, requires_extended_attributes: tld.requires_extended_attributes });
  const [msg, setMsg] = React.useState<string | null>(null);
  const dirty = v.registrar_account_id !== (tld.registrar_account_id ?? "") || v.manual !== tld.manual || v.dnssec_supported !== tld.dnssec_supported || v.lock_supported !== tld.lock_supported || v.requires_extended_attributes !== tld.requires_extended_attributes;
  return (
    <tr data-testid="tld-row">
      <td><span className="type-label">{tld.tld}</span><span className="type-body-sm block text-ink-muted">{tld.domains} {tld.domains === 1 ? "domain" : "domains"}</span></td>
      <td>
        <select aria-label={`Registrar for ${tld.tld}`} disabled={!canEdit} value={v.registrar_account_id} onChange={(e) => setV({ ...v, registrar_account_id: e.target.value })} className="type-body-sm h-9 rounded-md border border-line bg-surface px-2">
          <option value="">No registrar</option>
          {registrars.map((r) => <option key={r.id} value={r.id}>{r.label}</option>)}
        </select>
      </td>
      <td><Checkbox label="Manual" disabled={!canEdit} checked={v.manual} onChange={(e) => setV({ ...v, manual: e.target.checked })} /></td>
      <td><Checkbox label="Lock" disabled={!canEdit} checked={v.lock_supported} onChange={(e) => setV({ ...v, lock_supported: e.target.checked })} /></td>
      <td><Checkbox label="DNSSEC" disabled={!canEdit} checked={v.dnssec_supported} onChange={(e) => setV({ ...v, dnssec_supported: e.target.checked })} /></td>
      <td><Checkbox label="Extra data" disabled={!canEdit} checked={v.requires_extended_attributes} onChange={(e) => setV({ ...v, requires_extended_attributes: e.target.checked })} /></td>
      <td>{canEdit ? (
        <span className="inline-flex items-center gap-2">
          <Button size="sm" variant="secondary" disabled={!dirty} loading={pending} onClick={() => start(async () => {
            const r = await staffMutate("domains", `tlds/${tld.id}`, "PATCH", { ...v, registrar_account_id: v.registrar_account_id || null });
            setMsg(r.status === "ok" ? "Saved." : r.message ?? "Failed.");
            if (r.status === "ok") router.refresh();
          })}>Save</Button>
          {msg ? <span role="status" className="type-body-sm text-ink-muted">{msg}</span> : null}
        </span>
      ) : null}</td>
    </tr>
  );
}
