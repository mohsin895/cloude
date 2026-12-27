"use client";
import * as React from "react";
import Link from "next/link";
import { Field, Input, Select } from "@nelsis/ui";
import { KeyChoice, osLabel } from "@/components/compute/ComputeForms";
import { Notice } from "@/components/auth/Notice";
import { loadServerOptions, type OptionsResult } from "@/lib/compute/actions";
import type { PlanOptions } from "@/lib/compute/types";

/* The "server details" part of the order wizard: name, operating system and SSH keys. It appears only for plans that
   the API says are server plans, and what it offers comes from the API (images are those of the plan's provider). */

export type ComputeChoice = { hostname: string; os_template_id: string; ssh_key_ids: string[] };

export function ServerDetails({ planId, value, onChange, onKind }: { planId: string; value: ComputeChoice; onChange: (v: ComputeChoice) => void; onKind: (isServer: boolean) => void }) {
  const [data, setData] = React.useState<OptionsResult | undefined>(undefined);
  React.useEffect(() => {
    let live = true;
    setData(undefined);
    loadServerOptions(planId).then((d) => {
      if (!live) return;
      setData(d);
      onKind(Boolean(d));
      if (d && !("error" in d) && !d.options.os_templates.some((t) => t.id === value.os_template_id)) onChange({ ...value, os_template_id: d.options.os_templates[0]?.id ?? "", ssh_key_ids: [] });
    });
    return () => { live = false; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [planId]);

  if (!data) return null;
  if ("error" in data) return <Notice tone="danger" className="mb-4">{data.error} Reload the page to try again; you cannot order this server until the details load.</Notice>;
  const o = data.options;
  const valid = /^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/.test(value.hostname.toLowerCase());
  return (
    <div className="mb-4 flex flex-col gap-4 rounded-xl border border-line bg-surface-sunken p-5" data-testid="server-details">
      <p className="type-label text-ink">Server details</p>
      <p className="type-body-sm text-ink-muted">
        {o.specs.vcpu} vCPU · {o.specs.ram_mb ? Math.round(o.specs.ram_mb / 1024) : "—"} GB RAM · {o.specs.disk_gb} GB disk
        {o.gpu ? ` · ${o.gpu.count} × ${o.gpu.vendor} ${o.gpu.model} (${o.gpu.vram_gb} GB)` : ""}
      </p>
      <Field label="Server name" hint="Letters, digits and hyphens (up to 63). It becomes the server’s host name." error={value.hostname && !valid ? "Use letters, digits and hyphens only; do not start or end with a hyphen." : undefined}>
        <Input value={value.hostname} onChange={(e) => onChange({ ...value, hostname: e.target.value.toLowerCase() })} maxLength={63} autoComplete="off" spellCheck={false} data-testid="server-hostname" />
      </Field>
      <Field label={o.kind === "gpu" ? "Operating system and GPU driver" : "Operating system"}>
        <Select value={value.os_template_id} onChange={(e) => onChange({ ...value, os_template_id: e.target.value })} data-testid="server-os">
          {o.os_templates.map((t) => <option key={t.id} value={t.id}>{osLabel(t)}</option>)}
        </Select>
      </Field>
      {data.signedIn ? (
        (o.ssh_keys ?? []).length ? <KeyChoice keys={o.ssh_keys ?? []} value={value.ssh_key_ids} onChange={(ids) => onChange({ ...value, ssh_key_ids: ids })} />
          : <p className="type-body-sm text-ink-muted">No SSH keys saved. Without one, the provider gives you a one-time root password after setup. <Link href="/account/ssh-keys" className="underline">Add a key</Link> first if you prefer key login.</p>
      ) : <p className="type-body-sm text-ink-muted">Sign in to attach SSH keys. Without one, you get a one-time root password after setup.</p>}
    </div>
  );
}
