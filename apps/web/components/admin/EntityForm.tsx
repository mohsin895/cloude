"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button, Checkbox, Field, Input, Select, Textarea } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import type { FormState } from "@/lib/auth/form";
import { staffMutate, type StaffArea } from "@/app/admin/(console)/catalog/actions";

/* Schema-driven admin form. Values are kept as JSON and sent as-is to the staff catalog API, so the
   API's validation errors map straight back onto the fields (including nested rows, e.g.
   "values.1.prices.0.amount"). */

export type FieldDef =
  | { name: string; label: string; type: "text" | "textarea" | "money" | "minor" | "number" | "datetime" | "date"; required?: boolean; hint?: string; placeholder?: string; width?: "full" | "half" | "third" }
  | { name: string; label: string; type: "select"; options: { value: string; label: string }[]; required?: boolean; hint?: string; empty?: string; width?: "full" | "half" | "third" }
  | { name: string; label: string; type: "checkbox"; hint?: string; width?: "full" | "half" | "third" }
  | { name: string; label: string; type: "checkboxes"; options: { value: string; label: string }[]; hint?: string; width?: "full" | "half" | "third" }
  | { name: string; label: string; type: "list"; hint?: string; placeholder?: string; width?: "full" | "half" | "third" }
  | { name: string; label: string; type: "rows"; fields: FieldDef[]; hint?: string; addLabel?: string; width?: "full" };

type Values = Record<string, unknown>;

export function EntityForm({ fields, initial = {}, path, method, submitLabel = "Save", onSaved, extra, danger, resetOnSave, area = "catalog", idempotent }: {
  fields: FieldDef[]; initial?: Values; path: string; method: "POST" | "PUT" | "PATCH"; submitLabel?: string; area?: StaffArea;
  /** Send an Idempotency-Key minted once per form, renewed after a successful save (money-moving calls). */
  idempotent?: boolean;
  onSaved?: (data: Record<string, unknown>) => void; extra?: Values; danger?: { label: string; path: string; confirm: string }; resetOnSave?: boolean;
}) {
  const router = useRouter();
  const [values, setValues] = React.useState<Values>(() => normalise(fields, initial));
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const newKey = () => (idempotent ? crypto.randomUUID().replace(/-/g, "") : undefined);
  const [idemKey, setIdemKey] = React.useState<string | undefined>(newKey);

  const submit = (e: React.FormEvent) => {
    e.preventDefault();
    start(async () => {
      const res = await staffMutate(area, path, method, { ...serialise(fields, values), ...extra }, undefined, idemKey);
      setState(res);
      if (res.status === "ok") {
        setIdemKey(newKey());
        if (resetOnSave) setValues(normalise(fields, {}));
        onSaved?.(res.data ?? {});
        router.refresh();
      }
    });
  };
  const remove = () => {
    if (!danger || !window.confirm(danger.confirm)) return;
    start(async () => {
      const res = await staffMutate(area, danger.path, "DELETE");
      setState(res);
      if (res.status === "ok") router.refresh();
    });
  };

  return (
    <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
      <div className="grid gap-4 sm:grid-cols-6">
        {fields.map((f) => <FieldView key={f.name} def={f} value={values[f.name]} error={state.fieldErrors} path={f.name} onChange={(v) => setValues((x) => ({ ...x, [f.name]: v }))} />)}
      </div>
      {state.status !== "idle" ? <Notice tone={state.status === "ok" ? (state.message && state.message !== "Saved." ? "warning" : "success") : "danger"}>{state.message}{state.status === "error" && state.fieldErrors && Object.keys(state.fieldErrors).some((k) => !fields.some((f) => k === f.name || k.startsWith(f.name + "."))) ? ` ${Object.values(state.fieldErrors).join(" ")}` : ""}</Notice> : null}
      <div className="flex flex-wrap items-center gap-2">
        <Button type="submit" loading={pending}>{submitLabel}</Button>
        {danger ? <Button type="button" variant="ghost" className="text-danger" onClick={remove} disabled={pending}>{danger.label}</Button> : null}
      </div>
    </form>
  );
}

const WIDTH = { full: "sm:col-span-6", half: "sm:col-span-3", third: "sm:col-span-2" } as const;

function FieldView({ def, value, onChange, error, path }: { def: FieldDef; value: unknown; onChange: (v: unknown) => void; error?: Record<string, string>; path: string }) {
  const err = error?.[path];
  const cls = WIDTH[def.width ?? (def.type === "rows" || def.type === "textarea" || def.type === "checkboxes" ? "full" : "third")];
  switch (def.type) {
    case "checkbox":
      return <div className={`${cls} self-end pb-2`}><Checkbox label={def.label} description={def.hint} checked={Boolean(value)} onChange={(e) => onChange(e.currentTarget.checked)} />{err ? <p className="type-body-sm text-danger">{err}</p> : null}</div>;
    case "checkboxes": {
      const list = (value as string[]) ?? [];
      return (
        <fieldset className={cls}>
          <legend className="type-label mb-2 text-ink">{def.label}</legend>
          <div className="flex flex-wrap gap-x-5 gap-y-2">{def.options.map((o) => <Checkbox key={o.value} label={o.label} checked={list.includes(o.value)} onChange={(e) => onChange(e.currentTarget.checked ? [...list, o.value] : list.filter((x) => x !== o.value))} />)}</div>
          {def.hint ? <p className="type-body-sm mt-1 text-ink-muted">{def.hint}</p> : null}{err ? <p className="type-body-sm text-danger">{err}</p> : null}
        </fieldset>
      );
    }
    case "rows": {
      const rows = (value as Values[]) ?? [];
      return (
        <fieldset className={`${cls} rounded-lg border border-line p-3`}>
          <legend className="type-label px-1 text-ink">{def.label}</legend>
          {def.hint ? <p className="type-body-sm mb-2 text-ink-muted">{def.hint}</p> : null}
          {err ? <p className="type-body-sm mb-2 text-danger">{err}</p> : null}
          <div className="flex flex-col gap-3">
            {rows.map((row, i) => (
              <div key={i} className="grid gap-3 rounded-md bg-surface-sunken p-3 sm:grid-cols-6">
                {def.fields.map((f) => <FieldView key={f.name} def={f} value={row[f.name]} path={`${path}.${i}.${f.name}`} error={error} onChange={(v) => onChange(rows.map((r, j) => (j === i ? { ...r, [f.name]: v } : r)))} />)}
                <div className="flex items-end sm:col-span-6"><button type="button" className="type-body-sm text-danger hover:underline" onClick={() => onChange(rows.filter((_, j) => j !== i))}>Remove</button></div>
              </div>
            ))}
          </div>
          <button type="button" className="type-label mt-3 text-primary hover:underline" onClick={() => onChange([...rows, normalise(def.fields, {})])}>{def.addLabel ?? "Add row"}</button>
        </fieldset>
      );
    }
    case "select":
      return (
        <div className={cls}><Field label={def.label} hint={def.hint} error={err} required={def.required}>
          <Select value={String(value ?? "")} onChange={(e) => onChange(e.target.value)}>
            {def.empty !== undefined || !def.required ? <option value="">{def.empty ?? "—"}</option> : null}
            {def.options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </Select>
        </Field></div>
      );
    case "textarea":
      return <div className={cls}><Field label={def.label} hint={def.hint} error={err} required={def.required}><Textarea rows={3} value={String(value ?? "")} placeholder={def.placeholder} onChange={(e) => onChange(e.target.value)} /></Field></div>;
    case "list":
      return <div className={cls}><Field label={def.label} hint={def.hint ?? "Separate with commas."} error={err}><Input value={Array.isArray(value) ? (value as string[]).join(", ") : String(value ?? "")} placeholder={def.placeholder} onChange={(e) => onChange(e.target.value)} /></Field></div>;
    default:
      return (
        <div className={cls}><Field label={def.label} hint={def.hint} error={err} required={def.required}>
          <Input type={def.type === "number" ? "number" : def.type === "datetime" ? "datetime-local" : def.type === "date" ? "date" : "text"} inputMode={def.type === "money" || def.type === "minor" ? "decimal" : undefined}
            value={String(value ?? "")} placeholder={def.placeholder ?? (def.type === "money" || def.type === "minor" ? "0.00" : undefined)} onChange={(e) => onChange(e.target.value)} />
        </Field></div>
      );
  }
}

/** Initial values: API shapes → form shapes (datetimes to local input format, nulls to ""). */
/** "1234.5" → 123450; anything else stays as typed so the API reports it. */
function toMinorUnits(v: string): number | null {
  const t = v.trim();
  if (!/^\d+(\.\d{1,2})?$/.test(t)) return null;
  const [a, b = ""] = t.split(".");
  return Number(a) * 100 + Number((b + "00").slice(0, 2));
}

function normalise(fields: FieldDef[], v: Values): Values {
  const out: Values = {};
  for (const f of fields) {
    const raw = getPath(v, f.name);
    if (f.type === "rows") out[f.name] = Array.isArray(raw) ? (raw as Values[]).map((r) => normalise(f.fields, r)) : [];
    else if (f.type === "checkbox") out[f.name] = Boolean(raw);
    else if (f.type === "checkboxes") out[f.name] = Array.isArray(raw) ? raw : [];
    else if (f.type === "datetime") out[f.name] = typeof raw === "string" && raw ? toLocalInput(raw) : "";
    else if (f.type === "date") out[f.name] = typeof raw === "string" ? raw.slice(0, 10) : "";
    else if (f.type === "money" && typeof raw === "string") out[f.name] = trimMoney(raw);
    else if (f.type === "minor" && typeof raw === "number") out[f.name] = (raw / 100).toFixed(2);
    else out[f.name] = raw ?? "";
  }
  return out;
}

/** Form shapes → API payload: "" becomes null, numbers become numbers, lists become arrays, local datetimes become ISO. */
function serialise(fields: FieldDef[], v: Values): Values {
  const flat: Values = {};
  for (const f of fields) {
    const raw = v[f.name];
    const out = flat;
    if (f.type === "rows") out[f.name] = ((raw as Values[]) ?? []).map((r) => serialise(f.fields, r));
    else if (f.type === "checkbox") out[f.name] = Boolean(raw);
    else if (f.type === "checkboxes") out[f.name] = raw ?? [];
    else if (f.type === "list") out[f.name] = typeof raw === "string" ? raw.split(",").map((x) => x.trim()).filter(Boolean) : raw ?? [];
    else if (raw === "" || raw === undefined) out[f.name] = null;
    else if (f.type === "number") out[f.name] = Number(raw);
    else if (f.type === "minor") out[f.name] = toMinorUnits(String(raw)) ?? String(raw);
    else if (f.type === "datetime") out[f.name] = new Date(String(raw)).toISOString();
    else out[f.name] = typeof raw === "string" ? raw.trim() : raw;
  }
  // "applies_to.products" → { applies_to: { products } }
  const nested: Values = {};
  for (const [k, val] of Object.entries(flat)) {
    const parts = k.split(".");
    let node = nested;
    parts.slice(0, -1).forEach((p) => { node = (node[p] ??= {}) as Values; });
    node[parts.at(-1)!] = val;
  }
  return nested;
}

function getPath(v: Values, path: string): unknown {
  return path.split(".").reduce<unknown>((node, key) => (node && typeof node === "object" ? (node as Values)[key] : undefined), v);
}

function toLocalInput(iso: string): string {
  const d = new Date(iso);
  const pad = (n: number) => String(n).padStart(2, "0");
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function trimMoney(s: string): string {
  return s.includes(".") ? s.replace(/0+$/, "").replace(/\.$/, "") || "0" : s;
}

/** A single confirmed action button (end a price, delete a row, change a status). */
export function ActionButton({ path, method = "POST", body, label, confirm, variant = "ghost", className, area = "catalog" }: { path: string; method?: "POST" | "DELETE" | "PATCH" | "PUT"; body?: unknown; label: string; confirm?: string; variant?: "ghost" | "secondary" | "primary" | "danger"; className?: string; area?: StaffArea }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  const [msg, setMsg] = React.useState<string | null>(null);
  return (
    <span className="inline-flex items-center gap-2">
      <Button type="button" size="sm" variant={variant} className={className} loading={pending} onClick={() => {
        if (confirm && !window.confirm(confirm)) return;
        start(async () => {
          const res = await staffMutate(area, path, method, body);
          setMsg(res.status === "error" ? res.message ?? "Failed." : null);
          if (res.status === "ok") router.refresh();
        });
      }}>{label}</Button>
      {msg ? <span role="alert" className="type-body-sm text-danger">{msg}</span> : null}
    </span>
  );
}
