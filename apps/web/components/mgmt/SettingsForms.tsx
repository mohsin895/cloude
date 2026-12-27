"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import type { FormState } from "@/lib/auth/form";
import { staffMutate } from "@/app/admin/(console)/catalog/actions";

export type SettingKey = { key: string; label: string; type: string; default: string | number | null; value: string | number | null; is_set: boolean; min?: number; max?: number; help?: string; used_by?: string };

const input = "h-10 w-full rounded-md border border-line bg-surface px-3 type-body-md";

/* One settings group. An empty field removes the stored value, which puts the default back. The server
   validates every value against its registry; its messages are shown against the field. */
export function SettingsGroupForm({ group, keys }: { group: string; keys: SettingKey[] }) {
  const router = useRouter();
  const [values, setValues] = React.useState<Record<string, string>>(() => Object.fromEntries(keys.map((k) => [k.key, k.value === null || k.value === undefined ? "" : String(k.value)])));
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const submit = (e: React.FormEvent) => {
    e.preventDefault();
    start(async () => {
      const res = await staffMutate("mgmt", `settings/${group}`, "PUT", { values: Object.fromEntries(Object.entries(values).map(([k, v]) => [k, v.trim() === "" ? null : v.trim()])) }, "/admin/system");
      setState(res);
      if (res.status === "ok") router.refresh();
    });
  };
  const err = (k: string) => state.fieldErrors?.[`values.${k}`];
  return (
    <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
      <div className="grid gap-4 sm:grid-cols-2">
        {keys.map((k) => (
          <div key={k.key} className={k.type === "text" ? "sm:col-span-2" : undefined}>
            <label htmlFor={`${group}-${k.key}`} className="type-label mb-1 block text-ink">{k.label}</label>
            {k.type === "text" ? (
              <textarea id={`${group}-${k.key}`} rows={3} value={values[k.key]} onChange={(e) => setValues((v) => ({ ...v, [k.key]: e.target.value }))} className="w-full rounded-md border border-line bg-surface px-3 py-2 type-body-md" />
            ) : (
              <input id={`${group}-${k.key}`} value={values[k.key]} inputMode={k.type === "int" || k.type === "decimal" ? "decimal" : undefined} type={k.type === "email" ? "email" : "text"}
                placeholder={k.default === null ? "Not set" : `Default: ${k.default}`} onChange={(e) => setValues((v) => ({ ...v, [k.key]: e.target.value }))} className={input} aria-invalid={err(k.key) ? true : undefined} aria-describedby={`${group}-${k.key}-h`} />
            )}
            <p id={`${group}-${k.key}-h`} className="type-body-sm mt-1 text-ink-muted">
              {k.help ? `${k.help} ` : ""}{k.min !== undefined && k.max !== undefined ? `Allowed ${k.min}–${k.max}. ` : ""}{k.is_set ? "Using the saved value; clear it to go back to the default." : "Using the default."}{k.used_by ? ` Used by: ${k.used_by}.` : ""}
            </p>
            {err(k.key) ? <p role="alert" className="type-body-sm mt-1 text-danger">{err(k.key)}</p> : null}
          </div>
        ))}
      </div>
      {state.status !== "idle" ? <Notice tone={state.status === "ok" ? "success" : "danger"}>{state.message}</Notice> : null}
      <div><Button type="submit" loading={pending}>Save</Button></div>
    </form>
  );
}

export type Policy = { action: string; label: string; default_permission: string; configured: boolean; enabled: boolean; approver_permission: string; threshold_amount: string | null; threshold_currency: string | null; expires_hours: number };

/* One approval policy. "Enabled" means the action cannot run directly at or above the threshold: a second
   person must approve. With no threshold, every use needs approval. */
export function PolicyForm({ policy, permissions, currencies }: { policy: Policy; permissions: string[]; currencies: string[] }) {
  const router = useRouter();
  const [v, setV] = React.useState({ enabled: policy.enabled, approver_permission: policy.approver_permission, threshold_amount: policy.threshold_amount ? String(Number(policy.threshold_amount)) : "", threshold_currency: policy.threshold_currency ?? currencies[0] ?? "", expires_hours: String(policy.expires_hours) });
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const submit = (e: React.FormEvent) => {
    e.preventDefault();
    start(async () => {
      const res = await staffMutate("mgmt", `approval-policies/${policy.action}`, "PUT", { enabled: v.enabled, approver_permission: v.approver_permission, threshold_amount: v.threshold_amount.trim() || null, threshold_currency: v.threshold_amount.trim() ? v.threshold_currency : null, expires_hours: Number(v.expires_hours) }, "/admin/system");
      setState(res);
      if (res.status === "ok") router.refresh();
    });
  };
  const id = policy.action.replace(/\W/g, "-");
  return (
    <form onSubmit={submit} className="rounded-lg border border-line p-4" noValidate aria-labelledby={`p-${id}`}>
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h3 id={`p-${id}`} className="type-label text-ink">{policy.label}</h3>
        <label className="type-body-sm flex items-center gap-2"><input type="checkbox" checked={v.enabled} onChange={(e) => setV({ ...v, enabled: e.target.checked })} />Require approval</label>
      </div>
      <div className="grid gap-3 sm:grid-cols-4">
        <label className="type-body-sm flex flex-col gap-1 sm:col-span-2">Approver needs permission
          <input list="perm-list" value={v.approver_permission} onChange={(e) => setV({ ...v, approver_permission: e.target.value })} className={input} /></label>
        <label className="type-body-sm flex flex-col gap-1">From amount
          <input inputMode="decimal" value={v.threshold_amount} placeholder="Always" onChange={(e) => setV({ ...v, threshold_amount: e.target.value })} className={input} /></label>
        <label className="type-body-sm flex flex-col gap-1">Currency
          <select value={v.threshold_currency} onChange={(e) => setV({ ...v, threshold_currency: e.target.value })} className={input}>{currencies.map((c) => <option key={c}>{c}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">Expires after (hours)
          <input inputMode="numeric" value={v.expires_hours} onChange={(e) => setV({ ...v, expires_hours: e.target.value })} className={input} /></label>
      </div>
      <datalist id="perm-list">{permissions.map((p) => <option key={p} value={p} />)}</datalist>
      {Object.values(state.fieldErrors ?? {}).length ? <p role="alert" className="type-body-sm mt-2 text-danger">{Object.values(state.fieldErrors ?? {}).join(" ")}</p> : null}
      <div className="mt-3 flex items-center gap-3">
        <Button type="submit" size="sm" loading={pending}>Save policy</Button>
        {state.status === "ok" ? <span role="status" className="type-body-sm text-success">Saved.</span> : state.status === "error" ? <span role="alert" className="type-body-sm text-danger">{state.message}</span> : null}
        {!policy.configured ? <span className="type-body-sm text-ink-muted">Not configured: this action currently needs no approval.</span> : null}
      </div>
    </form>
  );
}
