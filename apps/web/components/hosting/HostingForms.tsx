"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button, Field, Input, Select, Textarea } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import type { FormState } from "@/lib/auth/form";
import { hostingMutate } from "@/lib/hosting/actions";

/* Forms of the customer hosting dashboard. Each one keeps an Idempotency-Key for its lifetime and
   renews it after a success, so a double click sends one change, and a second, deliberate change
   sends a new one. */

function useHosting(account: string) {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const [key, setKey] = React.useState(() => crypto.randomUUID().replace(/-/g, ""));
  const send = (sub: string, method: "POST" | "DELETE", body: Record<string, unknown>, after?: (s: FormState) => void) => start(async () => {
    const r = await hostingMutate(account, sub, method, body, key);
    setState(r);
    if (r.status === "ok") {
      setKey(crypto.randomUUID().replace(/-/g, ""));
      after?.(r);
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

function fieldError(state: FormState, name: string): string | undefined {
  return state.status === "error" ? state.fieldErrors?.[name] : undefined;
}

/** "Generate" fills a strong password the customer can copy; it is never shown again after sending. */
function PasswordInput({ name, error, label = "Password" }: { name: string; error?: string; label?: string }) {
  const [v, setV] = React.useState("");
  const [shown, setShown] = React.useState(false);
  const gen = () => {
    const chars = "abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!#%+-=@_";
    const a = new Uint32Array(20);
    crypto.getRandomValues(a);
    setV(Array.from(a, (n) => chars[n % chars.length]).join(""));
    setShown(true);
  };
  return (
    <Field label={label} error={error} hint="12–64 characters. Copy it now: it is sent to the panel and not stored by us.">
      <div className="flex gap-2">
        <Input name={name} type={shown ? "text" : "password"} value={v} onChange={(e) => setV(e.target.value)} required minLength={12} maxLength={64} autoComplete="new-password" className="font-mono" />
        <Button type="button" variant="secondary" size="sm" onClick={gen}>Generate</Button>
      </div>
    </Field>
  );
}

export function CreateDatabase({ account, prefix }: { account: string; prefix: string }) {
  const { state, pending, send } = useHosting(account);
  return (
    <form className="flex flex-col gap-3" data-testid="create-database" onSubmit={(e) => {
      e.preventDefault();
      const f = new FormData(e.currentTarget);
      send("databases", "POST", { name: f.get("name"), password: f.get("password") }, () => e.currentTarget?.reset());
    }}>
      <Result state={state} />
      <Field label="Database name" error={fieldError(state, "name")} hint={`Lower-case letters, digits and _ (up to 16). It will be ${prefix}<name>; the database user gets the same name.`}>
        <div className="flex items-center gap-1"><span className="type-mono-sm text-ink-muted">{prefix}</span><Input name="name" required pattern="[a-z0-9_]{1,16}" maxLength={16} /></div>
      </Field>
      <PasswordInput name="password" error={fieldError(state, "password")} label="Database user password" />
      <Button type="submit" loading={pending} className="self-start">Create database</Button>
    </form>
  );
}

export function DeleteButton({ account, sub, label, confirmText, body = {} }: { account: string; sub: string; label: string; confirmText: string; body?: Record<string, unknown> }) {
  const { state, pending, send } = useHosting(account);
  return (
    <span className="inline-flex items-center gap-2">
      <Button type="button" variant="ghost" size="sm" className="text-danger" loading={pending}
        onClick={() => { if (window.confirm(confirmText)) send(sub, sub.endsWith("/delete") ? "POST" : "DELETE", { confirm: true, ...body }); }}>{label}</Button>
      {state.status === "error" ? <span role="alert" className="type-body-sm text-danger">{state.message}</span> : null}
    </span>
  );
}

export function CreateFtp({ account, domain }: { account: string; domain: string }) {
  const { state, pending, send } = useHosting(account);
  return (
    <form className="flex flex-col gap-3" data-testid="create-ftp" onSubmit={(e) => {
      e.preventDefault();
      const f = new FormData(e.currentTarget);
      send("ftp", "POST", { login: f.get("login"), password: f.get("password"), directory: f.get("directory") || null, quota_mb: f.get("quota_mb") ? Number(f.get("quota_mb")) : null });
    }}>
      <Result state={state} />
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Login" error={fieldError(state, "login")} hint={`Signs in as login@${domain}`}><Input name="login" required pattern="[a-z0-9][a-z0-9._\-]{0,31}" /></Field>
        <Field label="Folder" error={fieldError(state, "directory")} hint="Inside your home folder, e.g. public_html/uploads"><Input name="directory" defaultValue="public_html" /></Field>
      </div>
      <PasswordInput name="password" error={fieldError(state, "password")} />
      <Field label="Quota (MB, blank = unlimited)"><Input name="quota_mb" type="number" min={0} /></Field>
      <Button type="submit" loading={pending} className="self-start">Create FTP account</Button>
    </form>
  );
}

export function AddDnsRecord({ account, domain }: { account: string; domain: string }) {
  const { state, pending, send } = useHosting(account);
  const [type, setType] = React.useState("A");
  return (
    <form className="flex flex-col gap-3" data-testid="add-dns" onSubmit={(e) => {
      e.preventDefault();
      const f = new FormData(e.currentTarget);
      send("dns", "POST", { domain, type, name: f.get("name"), value: f.get("value"), ttl: Number(f.get("ttl") || 3600), priority: type === "MX" ? Number(f.get("priority") || 10) : null });
    }}>
      <Result state={state} />
      <div className="grid gap-3 sm:grid-cols-6">
        <Field label="Type" className="sm:col-span-1"><Select value={type} onChange={(e) => setType(e.target.value)}>{["A", "AAAA", "CNAME", "MX", "TXT"].map((t) => <option key={t}>{t}</option>)}</Select></Field>
        <Field label="Name" error={fieldError(state, "name")} hint="@ for the domain itself" className="sm:col-span-2"><Input name="name" required defaultValue="@" /></Field>
        <Field label={type === "A" ? "IPv4 address" : type === "AAAA" ? "IPv6 address" : type === "TXT" ? "Text" : "Host name"} error={fieldError(state, "value")} className="sm:col-span-3"><Input name="value" required maxLength={255} /></Field>
        <Field label="TTL (seconds)" className="sm:col-span-2"><Input name="ttl" type="number" min={300} max={86400} defaultValue={3600} /></Field>
        {type === "MX" ? <Field label="Priority" className="sm:col-span-2"><Input name="priority" type="number" min={0} max={65535} defaultValue={10} /></Field> : null}
      </div>
      <Button type="submit" loading={pending} className="self-start">Add record</Button>
    </form>
  );
}

export function InstallCertificate({ account, domain, auto, manual }: { account: string; domain: string; auto: boolean; manual: boolean }) {
  const { state, pending, send } = useHosting(account);
  return (
    <div className="flex flex-col gap-4">
      <Result state={state} />
      {auto ? (
        <div className="flex flex-wrap items-center gap-3">
          <Button type="button" variant="secondary" loading={pending} onClick={() => send("ssl/auto", "POST", {})}>Run automatic SSL now</Button>
          <span className="type-body-sm text-ink-muted">Issues or renews free certificates for your domains that point to this server.</span>
        </div>
      ) : null}
      {manual ? (
        <form className="flex flex-col gap-3" onSubmit={(e) => {
          e.preventDefault();
          const f = new FormData(e.currentTarget);
          send("ssl", "POST", { domain: f.get("domain"), certificate: f.get("certificate"), private_key: f.get("private_key"), ca_bundle: f.get("ca_bundle") || null });
        }}>
          <p className="type-label text-ink">Install your own certificate</p>
          <Field label="Domain"><Input name="domain" defaultValue={domain} required /></Field>
          <Field label="Certificate (PEM)" error={fieldError(state, "certificate")}><Textarea name="certificate" rows={5} required className="font-mono" placeholder="-----BEGIN CERTIFICATE-----" /></Field>
          <Field label="Private key (PEM)" error={fieldError(state, "private_key")} hint="Checked against the certificate, sent to the panel, and not kept by us."><Textarea name="private_key" rows={5} required className="font-mono" /></Field>
          <Field label="CA bundle (optional)"><Textarea name="ca_bundle" rows={3} className="font-mono" /></Field>
          <Button type="submit" loading={pending} className="self-start">Install certificate</Button>
        </form>
      ) : null}
    </div>
  );
}

export function SimpleAction({ account, sub, label, variant = "secondary", confirmText }: { account: string; sub: string; label: string; variant?: "primary" | "secondary" | "ghost"; confirmText?: string }) {
  const { state, pending, send } = useHosting(account);
  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      <Button type="button" variant={variant} size="sm" loading={pending} onClick={() => { if (!confirmText || window.confirm(confirmText)) send(sub, "POST", {}); }}>{label}</Button>
      {state.status !== "idle" ? <span role="status" className={`type-body-sm ${state.status === "error" ? "text-danger" : "text-ink-muted"}`}>{state.message}</span> : null}
    </span>
  );
}

export function PanelPassword({ account }: { account: string }) {
  const { state, pending, send } = useHosting(account);
  return (
    <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); send("password", "POST", { password: new FormData(e.currentTarget).get("password") }); }}>
      <Result state={state} />
      <PasswordInput name="password" error={fieldError(state, "password")} label="New control panel password" />
      <Button type="submit" variant="secondary" loading={pending} className="self-start">Change password</Button>
    </form>
  );
}

export function OpenPanel({ account }: { account: string }) {
  const { state, pending, send } = useHosting(account);
  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      <Button type="button" loading={pending} onClick={() => send("sso", "POST", {}, (r) => { const url = r.data?.url; if (typeof url === "string" && url.startsWith("https://")) window.open(url, "_blank", "noopener"); })}>
        Open control panel
      </Button>
      {state.status === "error" ? <span role="alert" className="type-body-sm text-danger">{state.message}</span> : null}
    </span>
  );
}

export function CreateClientAccount({ account }: { account: string }) {
  const { state, pending, send } = useHosting(account);
  return (
    <form className="flex flex-col gap-3" data-testid="create-client" onSubmit={(e) => {
      e.preventDefault();
      const f = new FormData(e.currentTarget);
      send("sub-accounts", "POST", { domain: f.get("domain"), email: f.get("email"), package: f.get("package") });
    }}>
      <Result state={state} />
      <div className="grid gap-3 sm:grid-cols-3">
        <Field label="Client’s domain" error={fieldError(state, "domain")}><Input name="domain" required placeholder="client-site.com" /></Field>
        <Field label="Client’s email" error={fieldError(state, "email")}><Input name="email" type="email" required /></Field>
        <Field label="Package (as named on your panel)" error={fieldError(state, "package")}><Input name="package" required /></Field>
      </div>
      <Button type="submit" loading={pending} className="self-start">Create client account</Button>
    </form>
  );
}

export function ClientTerminate({ account, sub, domain }: { account: string; sub: string; domain: string }) {
  const { state, pending, send } = useHosting(account);
  return (
    <span className="inline-flex items-center gap-2">
      <Button type="button" variant="ghost" size="sm" className="text-danger" loading={pending} onClick={() => {
        const typed = window.prompt(`This deletes ${domain} and all its data from the server. Type the domain to confirm.`);
        if (typed) send(`sub-accounts/${sub}/terminate`, "POST", { confirm: true, domain: typed.trim().toLowerCase() });
      }}>Delete</Button>
      {state.status === "error" ? <span role="alert" className="type-body-sm text-danger">{state.message}</span> : null}
    </span>
  );
}
