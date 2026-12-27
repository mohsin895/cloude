"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import type { FormState } from "@/lib/auth/form";
import type { Connection, PlatformEndpoint, Provider } from "@/lib/integrations/types";
import { staffMutate } from "../catalog/actions";

const input = "h-10 w-full rounded-md border border-line bg-surface px-3 type-body-md";
const CATS: [string, string][] = [["payment", "Payment"], ["cloud", "Cloud providers"], ["panel", "Hosting control panels"], ["registrar", "Domain registrars"], ["dns", "DNS providers"], ["email", "Email providers"], ["sms", "SMS gateways"], ["whatsapp", "WhatsApp"], ["chat", "Live chat"], ["cdn", "CDN"], ["monitoring", "Monitoring"], ["backup", "Backup"], ["security", "Security"], ["ai", "AI models"], ["analytics", "Analytics"], ["advertising", "Advertising"], ["crm", "CRM"], ["accounting", "Accounting"]];

export function OnceSecret({ label, value }: { label: string; value: string }) {
  const [copied, setCopied] = React.useState(false);
  return (
    <div className="rounded-lg border border-warning/30 bg-warning-soft p-4" role="status">
      <p className="type-label text-ink">{label}. Copy it now: it will not be shown again.</p>
      <code className="type-mono-sm mt-2 block break-all text-ink" data-testid="once-secret">{value}</code>
      <Button size="sm" variant="secondary" className="mt-3" onClick={() => { void navigator.clipboard.writeText(value); setCopied(true); }}>{copied ? "Copied" : "Copy"}</Button>
    </div>
  );
}

/** Credentials are typed into password-type fields and sent straight to the server. They are never read back: an edit form shows only whether each field is set. */
export function ConnectionForm({ provider, connection }: { provider: Provider; connection?: Connection }) {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const submit = (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const f = new FormData(e.currentTarget);
    const credentials: Record<string, string> = {};
    for (const fld of provider.fields) credentials[fld.key] = String(f.get(`cred_${fld.key}`) ?? "");
    const body = { label: String(f.get("label") ?? ""), environment: String(f.get("environment") ?? "sandbox"), api_version: String(f.get("api_version") ?? "") || null, base_url: String(f.get("base_url") ?? "").trim() || null, credentials };
    start(async () => {
      const res = connection ? await staffMutate("integrations", `connections/${connection.id}`, "PATCH", body) : await staffMutate("integrations", "connections", "POST", { ...body, provider: provider.slug });
      setState(res);
      if (res.status === "ok") {
        if (!connection && typeof res.data?.id === "string") router.push(`/admin/integrations/connections/${res.data.id}`);
        else router.refresh();
      }
    });
  };
  const err = (k: string) => state.fieldErrors?.[k];
  const setKeys = new Set((connection?.credentials ?? []).filter((c) => c.set).map((c) => c.key));
  return (
    <form onSubmit={submit} className="flex flex-col gap-4" noValidate autoComplete="off">
      {state.status === "error" ? <Notice tone="danger">{state.message}</Notice> : null}
      {state.status === "ok" && connection ? <Notice tone="success">Saved. Changing credentials, version, address or environment voids the last test; a production connection is switched off until it passes a new one.</Notice> : null}
      <div className="grid gap-4 sm:grid-cols-3">
        <label className="type-label flex flex-col gap-1">Label<input name="label" required defaultValue={connection?.label ?? ""} maxLength={120} className={input} placeholder="e.g. Main account" aria-invalid={err("label") ? true : undefined} />{err("label") ? <span role="alert" className="type-body-sm text-danger">{err("label")}</span> : null}</label>
        <label className="type-label flex flex-col gap-1">Environment<select name="environment" defaultValue={connection?.environment ?? "sandbox"} className={input}><option value="sandbox">Sandbox / test</option><option value="production">Production</option></select></label>
        <label className="type-label flex flex-col gap-1">API version<select name="api_version" defaultValue={connection?.api_version ?? provider.default_version ?? ""} className={input}>{provider.versions.length === 0 ? <option value="">Not versioned</option> : null}{provider.versions.map((v) => <option key={v.version} value={v.version}>{v.version} ({v.status})</option>)}</select></label>
      </div>
      {provider.base_url?.includes("{") || !provider.base_url ? <label className="type-label flex flex-col gap-1">Base URL for your account<input name="base_url" defaultValue={connection?.base_url ?? ""} className={input} placeholder={provider.base_url ?? "https://api.example.com"} aria-invalid={err("base_url") ? true : undefined} />{err("base_url") ? <span role="alert" className="type-body-sm text-danger">{err("base_url")}</span> : <span className="type-body-sm text-ink-muted">Only https, public addresses.</span>}</label> : <input type="hidden" name="base_url" value="" />}
      <fieldset className="grid gap-4 sm:grid-cols-2"><legend className="type-label mb-2 text-ink">Credentials (encrypted, never shown again)</legend>
        {provider.fields.map((f) => (
          <label key={f.key} className="type-label flex flex-col gap-1">{f.label}{f.required ? "" : " (optional)"}
            <input name={`cred_${f.key}`} type={f.secret ? "password" : "text"} autoComplete="off" spellCheck={false} className={input} placeholder={setKeys.has(f.key) ? "Saved. Leave empty to keep." : ""} aria-invalid={err(`credentials.${f.key}`) ? true : undefined} />
            {err(`credentials.${f.key}`) ? <span role="alert" className="type-body-sm text-danger">{err(`credentials.${f.key}`)}</span> : null}
          </label>
        ))}
      </fieldset>
      <div><Button type="submit" loading={pending}>{connection ? "Save changes" : "Create connection"}</Button></div>
    </form>
  );
}

export function TestPanel({ connection, canDetect }: { connection: Connection; canDetect: boolean }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  const [res, setRes] = React.useState<{ ok: boolean; message: string; caps: Record<string, boolean> | null; ms: number | null } | null>(null);
  const [err, setErr] = React.useState<string | null>(null);
  const run = (detect: boolean) => start(async () => {
    const r = await staffMutate("integrations", `connections/${connection.id}/test`, "POST", { detect_capabilities: detect });
    if (r.status === "ok") { const d = r.data as { ok: boolean; message: string; capabilities: Record<string, boolean> | null; latency_ms: number | null }; setRes({ ok: d.ok, message: d.message, caps: d.capabilities, ms: d.latency_ms }); setErr(null); router.refresh(); } else setErr(r.message ?? "The test could not run.");
  });
  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-wrap gap-2"><Button size="sm" onClick={() => run(false)} loading={pending}>Test connection</Button>{canDetect ? <Button size="sm" variant="secondary" onClick={() => run(true)} loading={pending}>Test and detect capabilities</Button> : null}</div>
      {err ? <Notice tone="danger">{err}</Notice> : null}
      {res ? <Notice tone={res.ok ? "success" : "danger"}>{res.message}{res.ms ? ` (${res.ms} ms)` : ""}{res.caps ? ` Detected: ${Object.entries(res.caps).map(([k, v]) => `${k} ${v ? "yes" : "no"}`).join(", ")}.` : ""}</Notice> : null}
    </div>
  );
}

export function ConnectionActions({ connection }: { connection: Connection }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  const [msg, setMsg] = React.useState<string | null>(null);
  const [secret, setSecret] = React.useState<string | null>(null);
  const run = (path: string, method: "POST" | "DELETE", then?: (d: Record<string, unknown>) => void, confirm?: string) => {
    if (confirm && !window.confirm(confirm)) return;
    start(async () => {
      const r = await staffMutate("integrations", path, method);
      if (r.status === "ok") { setMsg(null); then?.(r.data ?? {}); if (method === "DELETE") router.push("/admin/integrations/connections"); else router.refresh(); } else setMsg(r.message ?? "Failed.");
    });
  };
  const base = `connections/${connection.id}`;
  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-wrap gap-2">
        {connection.enabled ? <Button size="sm" variant="secondary" loading={pending} onClick={() => run(`${base}/disable`, "POST")}>Disable</Button> : <Button size="sm" loading={pending} onClick={() => run(`${base}/enable`, "POST")}>Enable</Button>}
        <Button size="sm" variant="secondary" loading={pending} onClick={() => run(`${base}/inbound-secret`, "POST", (d) => setSecret(String(d.webhook_secret ?? "")), "Create a new inbound signing secret? Senders using the old one will be rejected.")}>New inbound secret</Button>
        <Button size="sm" variant="ghost" className="text-danger" loading={pending} disabled={connection.enabled} onClick={() => run(base, "DELETE", undefined, "Delete this connection, its credentials and its history?")}>Delete</Button>
      </div>
      {connection.environment === "production" && !connection.enabled && !connection.can_enable_production ? <p className="type-body-sm text-ink-muted">A production connection can be enabled only after a successful test with its current credentials.</p> : null}
      {msg ? <Notice tone="danger">{msg}</Notice> : null}
      {secret ? <OnceSecret label="Inbound signing secret" value={secret} /> : null}
    </div>
  );
}

export function VersionsForm({ provider }: { provider: Provider }) {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const [rows, setRows] = React.useState(provider.versions.length ? provider.versions : [{ version: "", status: "current", note: "" }]);
  const [def, setDef] = React.useState(provider.default_version ?? "");
  const [path, setPath] = React.useState(provider.health?.path ?? "");
  const [base, setBase] = React.useState(provider.base_url ?? "");
  const save = () => start(async () => {
    const versions = rows.filter((r) => r.version.trim()).map((r) => ({ version: r.version.trim(), status: r.status, note: r.note || null }));
    const res = await staffMutate("integrations", `providers/${provider.slug}`, "PATCH", { versions, default_version: def || null, base_url: base || null, ...(provider.health && path ? { health: { path } } : {}) });
    setState(res);
    if (res.status === "ok") router.refresh();
  });
  return (
    <div className="flex flex-col gap-4">
      {state.status === "error" ? <Notice tone="danger">{state.message}</Notice> : null}
      {state.status === "ok" ? <Notice tone="success">Saved.</Notice> : null}
      <p className="type-body-sm text-ink-muted">These definitions were written from the provider’s public documentation and have not been checked against your account. Correct them here if a test shows they are wrong.</p>
      <div className="grid gap-3 sm:grid-cols-2"><label className="type-label flex flex-col gap-1">Base URL<input value={base} onChange={(e) => setBase(e.target.value)} className={input} /></label>
        {provider.health ? <label className="type-label flex flex-col gap-1">Health check path ({provider.health.method})<input value={path} onChange={(e) => setPath(e.target.value)} className={input} /></label> : null}</div>
      <div className="flex flex-col gap-2">{rows.map((r, i) => (
        <div key={i} className="grid gap-2 sm:grid-cols-[140px_160px_1fr_auto]">
          <input aria-label="Version" value={r.version} onChange={(e) => setRows(rows.map((x, j) => (j === i ? { ...x, version: e.target.value } : x)))} className={input} placeholder="v1" />
          <select aria-label="Status" value={r.status} onChange={(e) => setRows(rows.map((x, j) => (j === i ? { ...x, status: e.target.value } : x)))} className={input}>{["current", "preview", "deprecated", "retired"].map((s) => <option key={s}>{s}</option>)}</select>
          <input aria-label="Note" value={r.note ?? ""} onChange={(e) => setRows(rows.map((x, j) => (j === i ? { ...x, note: e.target.value } : x)))} className={input} placeholder="Note (optional)" />
          <Button size="sm" variant="ghost" onClick={() => setRows(rows.filter((_, j) => j !== i))}>Remove</Button>
        </div>))}
        <div><Button size="sm" variant="secondary" onClick={() => setRows([...rows, { version: "", status: "current", note: "" }])}>Add version</Button></div></div>
      <label className="type-label flex max-w-xs flex-col gap-1">Default version<select value={def} onChange={(e) => setDef(e.target.value)} className={input}><option value="">None</option>{rows.filter((r) => r.version.trim()).map((r) => <option key={r.version}>{r.version}</option>)}</select></label>
      <div><Button onClick={save} loading={pending}>Save definition</Button></div>
    </div>
  );
}

export function CustomProviderForm() {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const submit = (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const f = new FormData(e.currentTarget);
    start(async () => {
      const res = await staffMutate("integrations", "providers", "POST", { name: f.get("name"), category: f.get("category"), base_url: f.get("base_url"), auth_style: f.get("auth_style"), header_name: f.get("header_name") || null, health_path: f.get("health_path"), version: f.get("version") || null, docs_url: f.get("docs_url") || null });
      setState(res);
      if (res.status === "ok" && typeof res.data?.slug === "string") router.push(`/admin/integrations/directory/${res.data.slug}`);
    });
  };
  const e = (k: string) => state.fieldErrors?.[k];
  const f = (k: string, label: string, ph = "", req = true) => <label className="type-label flex flex-col gap-1">{label}<input name={k} required={req} placeholder={ph} className={input} aria-invalid={e(k) ? true : undefined} />{e(k) ? <span role="alert" className="type-body-sm text-danger">{e(k)}</span> : null}</label>;
  return (
    <form onSubmit={submit} className="grid gap-4 sm:grid-cols-2" noValidate>
      {state.status === "error" ? <div className="sm:col-span-2"><Notice tone="danger">{state.message}</Notice></div> : null}
      {f("name", "Name", "Acme API")}
      <label className="type-label flex flex-col gap-1">Category<select name="category" className={input}>{CATS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
      {f("base_url", "Base URL (https)", "https://api.acme.com")}
      {f("health_path", "Health check path", "/v1/ping")}
      <label className="type-label flex flex-col gap-1">Authentication<select name="auth_style" className={input}><option value="bearer">Bearer token</option><option value="header">API key in a header</option><option value="basic">Username and password</option><option value="query">API key in the query string</option></select></label>
      {f("header_name", "Header name (for API key in a header)", "X-API-Key", false)}
      {f("version", "API version", "v1", false)}
      {f("docs_url", "Documentation link", "https://docs.acme.com", false)}
      <div className="sm:col-span-2"><Button type="submit" loading={pending}>Add provider</Button></div>
    </form>
  );
}

export function EndpointForm({ events, endpoint }: { events: { type: string; description: string }[]; endpoint?: PlatformEndpoint }) {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const submit = (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const f = new FormData(e.currentTarget);
    const body = { url: String(f.get("url") ?? "").trim(), description: String(f.get("description") ?? "").trim() || null, events: f.getAll("events").map(String) };
    start(async () => { const res = endpoint ? await staffMutate("integrations", `webhooks/endpoints/${endpoint.id}`, "PATCH", body) : await staffMutate("integrations", "webhooks/endpoints", "POST", body); setState(res); if (res.status === "ok") router.refresh(); });
  };
  const secret = (state.data as { secret?: string } | undefined)?.secret;
  const sub = new Set(endpoint?.events ?? []);
  return (
    <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
      {state.status === "error" ? <Notice tone="danger">{state.message}{state.fieldErrors?.url ? ` ${state.fieldErrors.url}` : ""}</Notice> : null}
      {secret ? <OnceSecret label="Signing secret" value={secret} /> : null}
      <div className="grid gap-4 sm:grid-cols-2"><label className="type-label flex flex-col gap-1">URL (https)<input name="url" required defaultValue={endpoint?.url} className={input} /></label><label className="type-label flex flex-col gap-1">Description<input name="description" defaultValue={endpoint?.description ?? ""} className={input} /></label></div>
      <fieldset><legend className="type-label mb-2 text-ink">Events from every organisation</legend><div className="grid gap-2 sm:grid-cols-3">
        <label className="type-body-sm flex items-center gap-2"><input type="checkbox" name="events" value="*" defaultChecked={sub.has("*")} />All events</label>
        {events.map((ev) => <label key={ev.type} className="type-body-sm flex items-center gap-2"><input type="checkbox" name="events" value={ev.type} defaultChecked={sub.has(ev.type)} /><span className="type-mono-sm">{ev.type}</span></label>)}</div></fieldset>
      <div><Button type="submit" loading={pending}>{endpoint ? "Save" : "Add platform endpoint"}</Button></div>
    </form>
  );
}
