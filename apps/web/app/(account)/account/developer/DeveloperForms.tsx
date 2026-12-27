"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Badge, Button } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import type { FormState } from "@/lib/auth/form";
import type { ConsentInfo, OauthClient, WebhookEndpoint } from "@/lib/developer/types";
import { developerMutate } from "./actions";

const input = "h-10 w-full rounded-md border border-line bg-surface px-3 type-body-md";

/** A value shown exactly once (a client secret or a signing secret). Nothing here is stored in the browser. */
export function OnceSecret({ label, value }: { label: string; value: string }) {
  const [copied, setCopied] = React.useState(false);
  return (
    <div className="rounded-lg border border-warning/30 bg-warning-soft p-4" role="status">
      <p className="type-label text-ink">{label} — copy it now, it will not be shown again</p>
      <code className="type-mono-sm mt-2 block break-all text-ink" data-testid="once-secret">{value}</code>
      <Button size="sm" variant="secondary" className="mt-3" onClick={() => { void navigator.clipboard.writeText(value); setCopied(true); }}>{copied ? "Copied" : "Copy"}</Button>
    </div>
  );
}

export function OauthClientForm({ grantable, labels }: { grantable: string[]; labels: Record<string, string> }) {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const submit = (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const f = new FormData(e.currentTarget);
    start(async () => {
      const res = await developerMutate("developer/oauth/clients", "POST", {
        name: String(f.get("name") ?? ""), description: String(f.get("description") ?? "") || null, redirect_uris: String(f.get("redirect_uris") ?? "").split(/\s+/).filter(Boolean),
        scopes: f.getAll("scopes").map(String), confidential: f.get("confidential") === "1",
      });
      setState(res);
      if (res.status === "ok") router.refresh();
    });
  };
  const e = (k: string) => state.fieldErrors?.[k];
  const d = state.data as { client_secret?: string | null; client_id?: string } | undefined;
  return (
    <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
      {state.status === "error" ? <Notice tone="danger">{state.message}</Notice> : null}
      {state.status === "ok" ? <Notice tone="success">Application created. Client ID: <code>{d?.client_id}</code></Notice> : null}
      {d?.client_secret ? <OnceSecret label="Client secret" value={d.client_secret} /> : null}
      <div className="grid gap-4 sm:grid-cols-2">
        <label className="type-label flex flex-col gap-1">Application name<input name="name" required maxLength={100} className={input} aria-invalid={e("name") ? true : undefined} />{e("name") ? <span role="alert" className="type-body-sm text-danger">{e("name")}</span> : null}</label>
        <label className="type-label flex flex-col gap-1">Description (shown on the consent screen)<input name="description" maxLength={300} className={input} /></label>
      </div>
      <label className="type-label flex flex-col gap-1">Redirect URIs (one per line, https or http://localhost)
        <textarea name="redirect_uris" rows={3} required className="rounded-md border border-line bg-surface px-3 py-2 type-mono-sm" placeholder="https://app.example.com/callback" aria-invalid={e("redirect_uris") ? true : undefined} />
        {e("redirect_uris") ? <span role="alert" className="type-body-sm text-danger">{e("redirect_uris")}</span> : null}</label>
      <fieldset><legend className="type-label mb-2 text-ink">Most this application may ever ask for</legend>
        <div className="grid gap-2 sm:grid-cols-2">{grantable.map((p) => <label key={p} className="type-body-sm flex items-start gap-2"><input type="checkbox" name="scopes" value={p} className="mt-1" /><span>{labels[p] ?? p}<span className="block text-ink-muted">{p}</span></span></label>)}</div>
        {e("scopes") ? <p role="alert" className="type-body-sm mt-2 text-danger">{e("scopes")}</p> : null}</fieldset>
      <label className="type-body-sm flex items-start gap-2"><input type="checkbox" name="confidential" value="1" defaultChecked className="mt-1" /><span>Confidential client: it can keep a secret (a server). Untick for a mobile or browser app, which then relies on PKCE alone.</span></label>
      <div><Button type="submit" loading={pending}>Create application</Button></div>
    </form>
  );
}

export function OauthClientRow({ client }: { client: OauthClient }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  return (
    <tr>
      <td className="type-label text-ink">{client.name}{client.revoked ? <Badge tone="warning" className="ml-2">Revoked</Badge> : null}<span className="type-body-sm block text-ink-muted">{client.description}</span></td>
      <td className="type-mono-sm break-all">{client.client_id}<span className="type-body-sm block font-sans text-ink-muted">{client.confidential ? "Confidential" : "Public (PKCE)"}</span></td>
      <td className="type-body-sm">{client.scopes.join(", ")}</td>
      <td className="type-body-sm break-all">{client.redirect_uris.join(", ")}</td>
      <td className="tabular-nums">{client.active_tokens}</td>
      <td>{client.revoked ? null : <Button size="sm" variant="ghost" className="text-danger" loading={pending} onClick={() => { if (!window.confirm(`Revoke “${client.name}”? Every token it holds stops working immediately.`)) return; start(async () => { const r = await developerMutate(`developer/oauth/clients/${client.id}`, "DELETE"); if (r.status === "ok") router.refresh(); }); }}>Revoke</Button>}</td>
    </tr>
  );
}

export function WebhookForm({ events, endpoint }: { events: { type: string; description: string }[]; endpoint?: WebhookEndpoint }) {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const submit = (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    const f = new FormData(e.currentTarget);
    const body = { url: String(f.get("url") ?? "").trim(), description: String(f.get("description") ?? "").trim() || null, events: f.getAll("events").map(String) };
    start(async () => {
      const res = endpoint ? await developerMutate(`developer/webhooks/${endpoint.id}`, "PATCH", body) : await developerMutate("developer/webhooks", "POST", body);
      setState(res);
      if (res.status === "ok") router.refresh();
    });
  };
  const e = (k: string) => state.fieldErrors?.[k];
  const secret = (state.data as { secret?: string } | undefined)?.secret;
  const subscribed = new Set(endpoint?.events ?? ["*"]);
  return (
    <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
      {state.status === "error" ? <Notice tone="danger">{state.message}</Notice> : null}
      {state.status === "ok" && !secret ? <Notice tone="success">Saved.</Notice> : null}
      {secret ? <OnceSecret label="Signing secret" value={secret} /> : null}
      <label className="type-label flex flex-col gap-1">Endpoint URL (https, public address)<input name="url" required defaultValue={endpoint?.url} className={input} placeholder="https://example.com/hooks/nelsis" aria-invalid={e("url") ? true : undefined} />{e("url") ? <span role="alert" className="type-body-sm text-danger">{e("url")}</span> : null}</label>
      <label className="type-label flex flex-col gap-1">Description<input name="description" maxLength={200} defaultValue={endpoint?.description ?? ""} className={input} /></label>
      <fieldset><legend className="type-label mb-2 text-ink">Events</legend>
        <div className="grid gap-2 sm:grid-cols-2">
          <label className="type-body-sm flex items-start gap-2"><input type="checkbox" name="events" value="*" defaultChecked={subscribed.has("*")} className="mt-1" /><span>All events<span className="block text-ink-muted">Includes events added later</span></span></label>
          {events.map((ev) => <label key={ev.type} className="type-body-sm flex items-start gap-2"><input type="checkbox" name="events" value={ev.type} defaultChecked={subscribed.has(ev.type)} className="mt-1" /><span className="type-mono-sm">{ev.type}<span className="type-body-sm block font-sans text-ink-muted">{ev.description}</span></span></label>)}
        </div>
        {e("events") ? <p role="alert" className="type-body-sm mt-2 text-danger">{e("events")}</p> : null}</fieldset>
      <div><Button type="submit" loading={pending}>{endpoint ? "Save changes" : "Add endpoint"}</Button></div>
    </form>
  );
}

/** Test, rotate, switch on or off, delete. Rotating shows the new secret once. */
export function EndpointActions({ endpoint }: { endpoint: WebhookEndpoint }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  const [msg, setMsg] = React.useState<{ tone: "success" | "danger"; text: string } | null>(null);
  const [secret, setSecret] = React.useState<string | null>(null);
  const run = (path: string, method: "POST" | "PATCH" | "DELETE", body: unknown, ok: (d: Record<string, unknown>) => string, confirm?: string) => {
    if (confirm && !window.confirm(confirm)) return;
    start(async () => {
      const r = await developerMutate(path, method, body);
      if (r.status === "ok") { setMsg({ tone: "success", text: ok(r.data ?? {}) }); if (typeof r.data?.secret === "string") setSecret(r.data.secret); router.refresh(); } else setMsg({ tone: "danger", text: r.message ?? "Failed." });
    });
  };
  const base = `developer/webhooks/${endpoint.id}`;
  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-wrap gap-2">
        <Button size="sm" variant="secondary" loading={pending} onClick={() => run(`${base}/test`, "POST", undefined, (d) => (d.status === "delivered" ? "Test event delivered." : `Test event ${String(d.status)}: ${String(d.last_error ?? "HTTP " + d.last_status_code)}`))}>Send test event</Button>
        <Button size="sm" variant="secondary" loading={pending} onClick={() => run(`${base}/rotate-secret`, "POST", undefined, () => "New signing secret created. The old one no longer works.", "Rotate the signing secret? Your receiver must be updated with the new one.")}>Rotate secret</Button>
        <Button size="sm" variant="ghost" loading={pending} onClick={() => run(base, "PATCH", { enabled: !endpoint.enabled }, () => (endpoint.enabled ? "Endpoint switched off." : "Endpoint switched on."))}>{endpoint.enabled ? "Switch off" : "Switch on"}</Button>
        <Button size="sm" variant="ghost" className="text-danger" loading={pending} onClick={() => run(base, "DELETE", undefined, () => "Endpoint deleted.", "Delete this endpoint and its delivery history?")}>Delete</Button>
      </div>
      {msg ? <Notice tone={msg.tone}>{msg.text}</Notice> : null}
      {secret ? <OnceSecret label="New signing secret" value={secret} /> : null}
    </div>
  );
}

export function RetryButton({ id }: { id: string }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  return <Button size="sm" variant="ghost" loading={pending} onClick={() => start(async () => { const r = await developerMutate(`developer/webhook-deliveries/${id}/retry`, "POST"); if (r.status === "ok") router.refresh(); })}>Retry</Button>;
}

/** The consent screen. Approving asks the API for a one-time code and sends the browser back to the app. Nothing is kept here. */
export function ConsentForm({ info, req }: { info: ConsentInfo; req: { client_id: string; redirect_uri: string; scopes: string[]; code_challenge: string; code_challenge_method: string; state: string | null } }) {
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const missing = info.scopes.filter((s) => req.scopes.includes(s.scope) && !s.held);
  const approve = () => start(async () => {
    const res = await developerMutate("developer/oauth/authorize", "POST", { ...req });
    if (res.status === "ok" && typeof res.data?.redirect_to === "string") window.location.assign(res.data.redirect_to);
    else setState(res);
  });
  const deny = () => {
    const u = new URL(req.redirect_uri);
    u.searchParams.set("error", "access_denied");
    if (req.state) u.searchParams.set("state", req.state);
    window.location.assign(u.toString());
  };
  return (
    <div className="flex flex-col gap-4">
      {state.status === "error" ? <Notice tone="danger">{state.message}</Notice> : null}
      {missing.length ? <Notice tone="warning">Your role in {info.organization} does not include: {missing.map((m) => m.scope).join(", ")}. Approval will fail.</Notice> : null}
      <div className="flex gap-3"><Button onClick={approve} loading={pending}>Allow access</Button><Button variant="secondary" onClick={deny} disabled={pending}>Cancel</Button></div>
      <p className="type-body-sm text-ink-muted">You will be sent to {new URL(req.redirect_uri).host}. You can revoke this application at any time under Developer → OAuth apps.</p>
    </div>
  );
}
