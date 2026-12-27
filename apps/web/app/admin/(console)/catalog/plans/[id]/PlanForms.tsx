"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button, Checkbox, Input, Select } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import type { FormState } from "@/lib/auth/form";
import { catalogMutate } from "../../actions";

type Def = { id: string; key: string; label: string; data_type: string; unit: string | null; options: string[] | null; help: string | null };
type Val = { value_number: string | null; value_text: string | null; value_bool: boolean | null; value_list: string[] | null; unlimited: boolean; display: string | null } | null;

function useSave() {
  const router = useRouter();
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const save = (path: string, method: "PUT" | "POST", body: unknown) => start(async () => {
    const r = await catalogMutate(path, method, body);
    setState(r);
    if (r.status === "ok") router.refresh();
  });
  return { state, pending, save };
}

/** One row per attribute definition of the product's type, typed by the definition. */
export function AttributesForm({ planId, rows, canManage }: { planId: string; rows: { definition: Def; value: Val }[]; canManage: boolean }) {
  const init = Object.fromEntries(rows.map(({ definition: d, value: v }) => [d.key, {
    value: v ? (d.data_type === "boolean" ? String(Boolean(v.value_bool)) : d.data_type === "list" ? (v.value_list ?? []).join(", ") : v.value_number !== null ? String(Number(v.value_number)) : v.value_text ?? "") : "",
    unlimited: v?.unlimited ?? false, display: v?.display ?? "",
  }]));
  const [vals, setVals] = React.useState<Record<string, { value: string; unlimited: boolean; display: string }>>(init);
  const { state, pending, save } = useSave();
  const set = (k: string, patch: Partial<{ value: string; unlimited: boolean; display: string }>) => setVals((x) => ({ ...x, [k]: { ...x[k]!, ...patch } }));
  if (!rows.length) return <p className="type-body-md text-ink-muted">This product’s type has no attribute definitions. Add some on the Attributes page.</p>;
  return (
    <form onSubmit={(e) => { e.preventDefault(); save(`plans/${planId}/attributes`, "PUT", { values: rows.map(({ definition: d }) => ({ key: d.key, value: vals[d.key]!.value, unlimited: vals[d.key]!.unlimited, display: vals[d.key]!.display || null })) }); }}>
      <div className="overflow-x-auto rounded-lg border border-line">
        <table className="type-body-sm w-full">
          <thead className="bg-surface-sunken"><tr><th className="type-overline p-3 text-left text-ink-muted">Attribute</th><th className="type-overline p-3 text-left text-ink-muted">Value</th><th className="type-overline p-3 text-left text-ink-muted">Shown as (optional)</th></tr></thead>
          <tbody className="divide-y divide-line">
            {rows.map(({ definition: d }, i) => {
              const v = vals[d.key]!;
              const numeric = d.data_type === "integer" || d.data_type === "decimal";
              const err = state.fieldErrors?.[`values.${i}.value`];
              return (
                <tr key={d.id}>
                  <th scope="row" className="p-3 text-left font-normal"><span className="type-label text-ink">{d.label}</span><span className="block text-ink-muted">{d.data_type}{d.unit ? ` · ${d.unit}` : ""}</span></th>
                  <td className="p-3">
                    <div className="flex items-center gap-3">
                      {d.data_type === "enum" ? (
                        <Select size="sm" aria-label={d.label} value={v.value} disabled={!canManage} onChange={(e) => set(d.key, { value: e.target.value })}><option value="">—</option>{(d.options ?? []).map((o) => <option key={o}>{o}</option>)}</Select>
                      ) : d.data_type === "boolean" ? (
                        <Select size="sm" aria-label={d.label} value={v.value} disabled={!canManage} onChange={(e) => set(d.key, { value: e.target.value })}><option value="">—</option><option value="true">Included</option><option value="false">Not included</option></Select>
                      ) : (
                        <Input size="sm" aria-label={d.label} inputMode={numeric ? "decimal" : undefined} value={v.value} disabled={!canManage || v.unlimited} onChange={(e) => set(d.key, { value: e.target.value })} placeholder={d.data_type === "list" ? "Comma separated" : undefined} />
                      )}
                      {numeric ? <Checkbox label="Unlimited" checked={v.unlimited} disabled={!canManage} onChange={(e) => set(d.key, { unlimited: e.currentTarget.checked })} /> : null}
                    </div>
                    {err ? <p className="text-danger">{err}</p> : null}
                  </td>
                  <td className="p-3"><Input size="sm" aria-label={`${d.label} wording`} value={v.display} disabled={!canManage} onChange={(e) => set(d.key, { display: e.target.value })} placeholder={numeric ? "e.g. Unmetered" : ""} /></td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
      {state.status !== "idle" ? <Notice tone={state.status === "ok" ? "success" : "danger"} className="mt-3">{state.message}</Notice> : null}
      {canManage ? <Button type="submit" className="mt-3" loading={pending}>Save attributes</Button> : null}
    </form>
  );
}

type Loc = { id: string; code: string; city: string; country_code: string; location_status: string; status: string | null };

export function LocationsForm({ planId, locations, canManage }: { planId: string; locations: Loc[]; canManage: boolean }) {
  const [vals, setVals] = React.useState<Record<string, string>>(Object.fromEntries(locations.map((l) => [l.id, l.status ?? ""])));
  const { state, pending, save } = useSave();
  return (
    <form onSubmit={(e) => { e.preventDefault(); save(`plans/${planId}/locations`, "PUT", { locations: locations.filter((l) => vals[l.id]).map((l) => ({ location_id: l.id, status: vals[l.id] })) }); }}>
      <div className="grid gap-3 sm:grid-cols-3">
        {locations.map((l) => (
          <label key={l.id} className="flex flex-col gap-1 rounded-md border border-line p-3">
            <span className="type-label text-ink">{l.city} <span className="type-body-sm text-ink-muted">{l.country_code}{l.location_status !== "live" ? ` · ${l.location_status.replace("_", " ")}` : ""}</span></span>
            <Select size="sm" value={vals[l.id]} disabled={!canManage} onChange={(e) => setVals((x) => ({ ...x, [l.id]: e.target.value }))}>
              <option value="">Not offered</option><option value="available">Available</option><option value="limited">Limited</option><option value="sold_out">Sold out</option><option value="hidden">Hidden</option>
            </Select>
          </label>
        ))}
      </div>
      {state.status !== "idle" ? <Notice tone={state.status === "ok" ? "success" : "danger"} className="mt-3">{state.message}</Notice> : null}
      {canManage ? <Button type="submit" className="mt-3" loading={pending}>Save locations</Button> : null}
    </form>
  );
}

export function RequirementsForm({ planId, requirements, resources, canManage }: { planId: string; requirements: { resource: string; units: number }[]; resources: string[]; canManage: boolean }) {
  const [rows, setRows] = React.useState(requirements.length ? requirements.map((r) => ({ resource: r.resource, units: String(r.units) })) : []);
  const { state, pending, save } = useSave();
  return (
    <form onSubmit={(e) => { e.preventDefault(); save(`plans/${planId}/requirements`, "PUT", { requirements: rows.filter((r) => r.resource).map((r) => ({ resource: r.resource.trim(), units: Number(r.units) })) }); }}>
      <datalist id="resources">{resources.map((r) => <option key={r} value={r} />)}</datalist>
      <div className="flex flex-col gap-2">
        {rows.map((r, i) => (
          <div key={i} className="flex items-center gap-2">
            <Input size="sm" list="resources" aria-label="Resource" placeholder="e.g. vcpu, ram_gb, gpu:l40s" value={r.resource} disabled={!canManage} onChange={(e) => setRows((x) => x.map((y, j) => (j === i ? { ...y, resource: e.target.value } : y)))} />
            <Input size="sm" type="number" min={1} aria-label="Units per instance" value={r.units} disabled={!canManage} onChange={(e) => setRows((x) => x.map((y, j) => (j === i ? { ...y, units: e.target.value } : y)))} />
            {canManage ? <button type="button" className="type-body-sm text-danger" onClick={() => setRows((x) => x.filter((_, j) => j !== i))}>Remove</button> : null}
          </div>
        ))}
      </div>
      {canManage ? <button type="button" className="type-label mt-2 text-primary" onClick={() => setRows((x) => [...x, { resource: "", units: "1" }])}>Add resource</button> : null}
      {state.status !== "idle" ? <Notice tone={state.status === "ok" ? "success" : "danger"} className="mt-3">{state.message}{state.fieldErrors ? ` ${Object.values(state.fieldErrors).join(" ")}` : ""}</Notice> : null}
      {canManage ? <div><Button type="submit" className="mt-3" loading={pending}>Save capacity needs</Button></div> : null}
    </form>
  );
}
