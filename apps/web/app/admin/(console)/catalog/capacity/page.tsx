import type { Metadata } from "next";
import { Badge, UsageMeter } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { staffCatalog } from "@/lib/admin/catalog";
import { formatDateTime } from "@/lib/auth/format";
import { getStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Capacity" };

type Pool = { id: string; location_code: string; city: string; resource: string; label: string; total_units: number; reserved_units: number; used: number; free: number; source: string; notes: string | null; verified_at: string | null; stale: boolean; plans: { id: string; name: string; units: number; free_instances: number }[] };

const EDIT: FieldDef[] = [
  { name: "label", label: "Label", type: "text", required: true, width: "half" },
  { name: "total_units", label: "Total units", type: "number", required: true },
  { name: "reserved_units", label: "Held back", type: "number", required: true, hint: "For operations or failover." },
  { name: "notes", label: "Source / notes", type: "text", width: "full", placeholder: "e.g. Rack inventory 12 Dec, provider order #123" },
  { name: "confirm", label: "These figures come from our inventory or the provider, not an estimate", type: "checkbox", width: "full" },
];

export default async function CapacityPage() {
  const me = await getStaff();
  const canManage = Boolean(me?.permissions.includes("capacity.manage"));
  const res = await staffCatalog<Pool[]>("capacity");
  const locations = res.ok ? ((res.meta.locations ?? []) as { id: string; code: string; city: string }[]) : [];
  const resources = res.ok ? ((res.meta.resources ?? []) as string[]) : [];
  const create: FieldDef[] = [
    { name: "location_id", label: "Location", type: "select", required: true, options: locations.map((l) => ({ value: l.id, label: l.city })) },
    { name: "resource", label: "Resource", type: "text", required: true, hint: resources.length ? `Plans use: ${resources.join(", ")}` : "e.g. vcpu, ram_gb, gpu:l40s" },
    ...EDIT,
  ];
  return (
    <>
      <PageHeader title="Capacity" description="What can be sold in each location. Only figures your team records here (or a provider integration syncs) limit orders; usage is counted from live services. Plans without a pool are offered as “confirmed before provisioning”, never as stock." />
      {(res.ok ? res.data : []).length === 0 ? <Notice tone="info" className="mb-6">No capacity recorded. Availability is then set only by each plan’s location status.</Notice> : null}
      <div className="mb-8 grid gap-4 lg:grid-cols-2">
        {(res.ok ? res.data : []).map((p) => (
          <article key={p.id} className="rounded-xl border border-line bg-surface p-5">
            <div className="mb-3 flex items-start justify-between gap-2">
              <div><h2 className="type-heading-sm text-ink">{p.label}</h2><p className="type-body-sm text-ink-muted">{p.city} · {p.resource} · {p.source}</p></div>
              {p.stale ? <Badge tone="warning">Confirm figures</Badge> : <Badge tone="success">Confirmed</Badge>}
            </div>
            <UsageMeter label="Used by live services" used={p.used} total={Math.max(1, p.total_units - p.reserved_units)} unit="units" />
            <p className="type-body-sm mt-2 text-ink-muted">{p.free} free of {p.total_units} ({p.reserved_units} held back) · {p.verified_at ? `confirmed ${formatDateTime(p.verified_at)}` : "never confirmed"}</p>
            {p.notes ? <p className="type-body-sm mt-1 text-ink-muted">{p.notes}</p> : null}
            {p.plans.length ? <ul className="type-body-sm mt-3 flex flex-col gap-0.5">{p.plans.map((x) => <li key={x.id} className="flex justify-between gap-3"><span className="text-ink">{x.name}</span><span className="text-ink-muted">{x.units} each · room for {x.free_instances}</span></li>)}</ul> : <p className="type-body-sm mt-3 text-ink-muted">No plan in this location uses this resource.</p>}
            {canManage && p.source === "manual" ? <details className="mt-3"><summary className="type-label cursor-pointer text-primary">Update figures</summary><div className="pt-3"><EntityForm fields={EDIT} initial={{ ...p, confirm: false }} path={`capacity/${p.id}`} method="PUT" danger={{ label: "Delete pool", path: `capacity/${p.id}`, confirm: "Delete this pool? Plans using it become “confirmed before provisioning”." }} /></div></details> : null}
          </article>
        ))}
      </div>
      {canManage ? <Section title="Record a capacity pool"><EntityForm fields={create} initial={{ reserved_units: 0 }} path="capacity" method="POST" submitLabel="Record pool" resetOnSave /></Section> : null}
    </>
  );
}
