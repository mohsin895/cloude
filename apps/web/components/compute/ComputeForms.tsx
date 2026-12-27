"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button, Checkbox, Field, Input, Select } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import type { FormState } from "@/lib/auth/form";
import { addSshKey, deleteSshKey, revokeAgent, serverMutate, serverSecret } from "@/lib/compute/actions";
import { ACTION_TEXT, type FirewallRule, type IpAddress, type OsTemplate, type ServerAction, type SshKey } from "@/lib/compute/types";

/* Forms of the customer server dashboard. Each form keeps an Idempotency-Key for its lifetime and renews it after a
   success, so a double click sends one change and a second, deliberate change sends a new one. */

function useServer(server: string) {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const [key, setKey] = React.useState(() => crypto.randomUUID().replace(/-/g, ""));
  const send = (sub: string, method: "POST" | "PUT", body: Record<string, unknown>, after?: () => void) => start(async () => {
    const r = await serverMutate(server, sub, method, body, key);
    setState(r);
    if (r.status === "ok") {
      setKey(crypto.randomUUID().replace(/-/g, ""));
      after?.();
      router.refresh();
    }
  });
  return { state, pending, send };
}

function Result({ state }: { state: FormState }) {
  if (state.status === "idle") return null;
  const fields = state.status === "error" && state.fieldErrors ? Object.values(state.fieldErrors).join(" ") : "";
  return <Notice tone={state.status === "ok" ? "success" : "danger"}>{state.message} {fields}</Notice>;
}

/** Power, rescue and backup-schedule buttons. Only the actions the API says are possible right now are passed in. */
export function PowerControls({ server, actions }: { server: string; actions: ServerAction[] }) {
  const { state, pending, send } = useServer(server);
  const shown = (["start", "reboot", "stop", "force_stop", "hard_reboot", "rescue_on", "rescue_off", "auto_backup_on", "auto_backup_off"] as const).filter((a) => actions.includes(a));
  if (!shown.length) return <p className="type-body-sm text-ink-muted">No changes are possible right now.</p>;
  return (
    <div className="flex flex-col gap-3" data-testid="power-controls">
      <Result state={state} />
      <div className="flex flex-wrap gap-2">
        {shown.map((a) => (
          <Button key={a} type="button" size="sm" variant={a === "start" || a === "reboot" ? "secondary" : "ghost"} loading={pending} data-testid={`action-${a}`}
            onClick={() => { const c = ACTION_TEXT[a]?.confirm; if (!c || window.confirm(c)) send(`actions/${a}`, "POST", {}); }}>{ACTION_TEXT[a]?.label ?? a}</Button>
        ))}
      </div>
    </div>
  );
}

/** Reinstall wipes the disk: the server's name must be typed back. */
export function ReinstallForm({ server, hostname, templates, keys }: { server: string; hostname: string; templates: OsTemplate[]; keys: SshKey[] }) {
  const { state, pending, send } = useServer(server);
  const [os, setOs] = React.useState(templates[0]?.id ?? "");
  const [typed, setTyped] = React.useState("");
  const [chosen, setChosen] = React.useState<string[]>([]);
  return (
    <form className="flex flex-col gap-3" data-testid="reinstall" onSubmit={(e) => { e.preventDefault(); send("reinstall", "POST", { os_template_id: os, confirm_hostname: typed, ssh_key_ids: chosen }, () => setTyped("")); }}>
      <Result state={state} />
      <Notice tone="warning">Reinstalling erases everything on the server’s disk. Take a snapshot first if you need anything on it.</Notice>
      <Field label="Operating system"><Select value={os} onChange={(e) => setOs(e.target.value)}>{templates.map((t) => <option key={t.id} value={t.id}>{osLabel(t)}</option>)}</Select></Field>
      {keys.length ? <KeyChoice keys={keys} value={chosen} onChange={setChosen} /> : null}
      <Field label={`Type ${hostname} to confirm`}><Input value={typed} onChange={(e) => setTyped(e.target.value)} autoComplete="off" spellCheck={false} /></Field>
      <Button type="submit" variant="danger" loading={pending} disabled={typed.trim().toLowerCase() !== hostname.toLowerCase() || !os} className="self-start">Reinstall server</Button>
    </form>
  );
}

export function osLabel(t: OsTemplate): string {
  return t.kind === "gpu_driver" ? `${t.name}${t.driver_version ? ` · driver ${t.driver_version}` : ""}${t.cuda_version ? ` · CUDA ${t.cuda_version}` : ""}` : t.name;
}

export function KeyChoice({ keys, value, onChange }: { keys: SshKey[]; value: string[]; onChange: (v: string[]) => void }) {
  return (
    <fieldset className="flex flex-col gap-2">
      <legend className="type-label text-ink">SSH keys to install</legend>
      {keys.map((k) => (
        <Checkbox key={k.id} label={`${k.name} (${k.fingerprint})`} checked={value.includes(k.id)} onChange={(e) => onChange(e.target.checked ? [...value, k.id] : value.filter((x) => x !== k.id))} />
      ))}
    </fieldset>
  );
}

export function CreateImage({ server, kind, hint }: { server: string; kind: "snapshots" | "backups"; hint?: string }) {
  const { state, pending, send } = useServer(server);
  const [name, setName] = React.useState("");
  return (
    <form className="flex flex-col gap-3" data-testid={`create-${kind}`} onSubmit={(e) => { e.preventDefault(); send(kind, "POST", { name }, () => setName("")); }}>
      <Result state={state} />
      <Field label="Name" hint={hint ?? "Letters, digits, - and _ (up to 40), starting with a letter."}><Input value={name} onChange={(e) => setName(e.target.value)} pattern="[A-Za-z][A-Za-z0-9_-]{0,39}" maxLength={40} required /></Field>
      <Button type="submit" loading={pending} className="self-start">{kind === "snapshots" ? "Create snapshot" : "Create backup"}</Button>
    </form>
  );
}

export function ImageActions({ server, kind, id, name, hostname, canRestore, canDelete }: { server: string; kind: "snapshots" | "backups"; id: string; name: string; hostname: string; canRestore: boolean; canDelete: boolean }) {
  const { state, pending, send } = useServer(server);
  return (
    <span className="flex flex-col items-start gap-1">
      <span className="flex gap-1">
        {canRestore ? <Button type="button" size="sm" variant="ghost" loading={pending} onClick={() => {
          const typed = window.prompt(`Restoring “${name}” replaces everything on the server with that copy. Type ${hostname} to confirm.`);
          if (typed !== null) send(`${kind}/${id}/restore`, "POST", { confirm_hostname: typed });
        }}>Restore</Button> : null}
        {canDelete ? <Button type="button" size="sm" variant="ghost" className="text-danger" loading={pending} onClick={() => { if (window.confirm(`Delete “${name}”? This cannot be undone.`)) send(`${kind}/${id}/delete`, "POST", {}); }}>Delete</Button> : null}
      </span>
      {state.status === "error" ? <span className="type-body-sm text-danger">{state.message}</span> : null}
    </span>
  );
}

type RuleDraft = { protocol: "tcp" | "udp" | "icmp"; port: string; cidrs: string; description: string };

/** Inbound rules, one list per server. A rule with no sources is refused by the API; the default is deny. */
export function FirewallEditor({ server, initial }: { server: string; initial: FirewallRule[] }) {
  const { state, pending, send } = useServer(server);
  const [rules, setRules] = React.useState<RuleDraft[]>(() => initial.map((r) => ({ protocol: r.protocol, port: r.port ?? "", cidrs: r.cidrs.join(", "), description: r.description ?? "" })));
  const set = (i: number, patch: Partial<RuleDraft>) => setRules((rs) => rs.map((r, j) => (j === i ? { ...r, ...patch } : r)));
  return (
    <form className="flex flex-col gap-4" data-testid="firewall" onSubmit={(e) => {
      e.preventDefault();
      send("firewall", "PUT", { rules: rules.map((r) => ({ protocol: r.protocol, port: r.protocol === "icmp" ? null : r.port.trim(), cidrs: r.cidrs.split(/[,\s]+/).filter(Boolean), description: r.description.trim() || null })) });
    }}>
      <Result state={state} />
      {rules.length === 0 ? <p className="type-body-sm text-ink-muted">No rules: the provider’s default applies. Saving an empty list removes all rules.</p> : null}
      {rules.map((r, i) => (
        <div key={i} className="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-6">
          <Field label="Protocol" className="sm:col-span-1"><Select value={r.protocol} onChange={(e) => set(i, { protocol: e.target.value as RuleDraft["protocol"] })}><option value="tcp">TCP</option><option value="udp">UDP</option><option value="icmp">ICMP (ping)</option></Select></Field>
          <Field label="Port or range" className="sm:col-span-1"><Input value={r.port} disabled={r.protocol === "icmp"} onChange={(e) => set(i, { port: e.target.value })} placeholder="22 or 8000-8100" /></Field>
          <Field label="Allowed from" hint="Addresses or networks, comma separated. 0.0.0.0/0 is everyone." className="sm:col-span-2"><Input value={r.cidrs} onChange={(e) => set(i, { cidrs: e.target.value })} placeholder="203.0.113.7, 10.0.0.0/8" required /></Field>
          <Field label="Note" className="sm:col-span-1"><Input value={r.description} onChange={(e) => set(i, { description: e.target.value })} maxLength={60} /></Field>
          <div className="flex items-end sm:col-span-1"><Button type="button" variant="ghost" size="sm" className="text-danger" onClick={() => setRules((rs) => rs.filter((_, j) => j !== i))}>Remove</Button></div>
        </div>
      ))}
      <div className="flex gap-2">
        <Button type="button" variant="secondary" size="sm" disabled={rules.length >= 50} onClick={() => setRules((rs) => [...rs, { protocol: "tcp", port: "", cidrs: "0.0.0.0/0, ::/0", description: "" }])}>Add a rule</Button>
        <Button type="submit" loading={pending}>Save firewall</Button>
      </div>
    </form>
  );
}

export function RdnsForm({ server, ips }: { server: string; ips: IpAddress[] }) {
  const { state, pending, send } = useServer(server);
  const [ip, setIp] = React.useState(ips[0]?.address ?? "");
  const [ptr, setPtr] = React.useState(ips[0]?.rdns ?? "");
  return (
    <form className="flex flex-col gap-3" data-testid="rdns" onSubmit={(e) => { e.preventDefault(); send("rdns", "PUT", { ip, ptr: ptr.trim() || null }); }}>
      <Result state={state} />
      <Field label="IP address"><Select value={ip} onChange={(e) => { setIp(e.target.value); setPtr(ips.find((i) => i.address === e.target.value)?.rdns ?? ""); }}>{ips.map((i) => <option key={i.address} value={i.address}>{i.address}</option>)}</Select></Field>
      <Field label="Reverse DNS name" hint="A host name that already points back at this address, e.g. mail.example.com. Leave empty to reset."><Input value={ptr} onChange={(e) => setPtr(e.target.value)} maxLength={253} spellCheck={false} /></Field>
      <Button type="submit" loading={pending} className="self-start">Save reverse DNS</Button>
    </form>
  );
}

/** Secrets are fetched when asked for and live only in this component's state. */
export function SecretReveal({ server, kind, label, note }: { server: string; kind: "root-password" | "console" | "agent"; label: string; note: string }) {
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const data = state.status === "ok" ? (state.data as Record<string, unknown> | undefined) : undefined;
  return (
    <div className="flex flex-col gap-3" data-testid={`secret-${kind}`}>
      <p className="type-body-sm text-ink-muted">{note}</p>
      <Button type="button" variant="secondary" size="sm" loading={pending} className="self-start" onClick={() => start(async () => setState(await serverSecret(server, kind)))}>{label}</Button>
      {state.status === "error" ? <Notice tone="danger">{state.message}</Notice> : null}
      {data ? (
        <dl className="type-body-sm grid gap-1 rounded-lg bg-surface-sunken p-3">
          {Object.entries(data).filter(([, v]) => typeof v === "string" || typeof v === "number").map(([k, v]) => (
            <React.Fragment key={k}><dt className="text-ink-muted">{k.replace(/_/g, " ")}</dt><dd className="type-mono-sm break-all" data-testid={`secret-${k}`}>{String(v)}</dd></React.Fragment>
          ))}
        </dl>
      ) : null}
      {kind === "agent" && data ? <RevokeAgent server={server} /> : null}
    </div>
  );
}

export function RevokeAgent({ server }: { server: string }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  return <Button type="button" variant="ghost" size="sm" className="self-start text-danger" loading={pending} onClick={() => { if (window.confirm("Revoke the agent token? The agent on the server stops reporting.")) start(async () => { await revokeAgent(server); router.refresh(); }); }}>Revoke token</Button>;
}

export function SshKeyForm() {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const [name, setName] = React.useState("");
  const [key, setKey] = React.useState("");
  return (
    <form className="flex flex-col gap-3" data-testid="ssh-key-form" onSubmit={(e) => {
      e.preventDefault();
      start(async () => { const r = await addSshKey(name, key); setState(r); if (r.status === "ok") { setName(""); setKey(""); router.refresh(); } });
    }}>
      {state.status !== "idle" ? <Notice tone={state.status === "ok" ? "success" : "danger"}>{state.message}</Notice> : null}
      <Field label="Name" hint="So you can tell your keys apart, e.g. “Work laptop”."><Input value={name} onChange={(e) => setName(e.target.value)} maxLength={80} required /></Field>
      <Field label="Public key" hint="The contents of your .pub file (ssh-ed25519 …, ssh-rsa … with at least 2048 bits, or ecdsa-sha2-…). Never paste a private key."><textarea className="type-mono-sm min-h-24 w-full rounded-lg border border-line bg-surface px-3 py-2" value={key} onChange={(e) => setKey(e.target.value)} maxLength={4096} required spellCheck={false} /></Field>
      <Button type="submit" loading={pending} className="self-start">Save key</Button>
    </form>
  );
}

export function DeleteKey({ id, name }: { id: string; name: string }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  return <Button type="button" variant="ghost" size="sm" className="text-danger" loading={pending} onClick={() => { if (window.confirm(`Remove the key “${name}”?`)) start(async () => { await deleteSshKey(id); router.refresh(); }); }}>Remove</Button>;
}
