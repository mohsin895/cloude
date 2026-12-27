import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { Status, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { StatusIncident } from "@/lib/api/types";

export const metadata: Metadata = { title: "Service status" };
export const dynamic = "force-dynamic";

type Admin = { components: { id: string; slug: string; name: string; group_name: string | null; description: string | null; sort: number; visible: boolean }[]; incidents: (StatusIncident & { published: boolean; subscribers_notified_at: string | null })[]; subscribers: { confirmed: number } };

export default async function StatusAdmin() {
  await requireStaff("status.manage");
  const r = await backend<Admin>("/staff/status", { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const { components, incidents, subscribers } = r.data;
  const compOptions = components.map((c) => ({ value: c.id, label: c.name }));
  const compFields: FieldDef[] = [
    { name: "name", label: "Name", type: "text", required: true, width: "third" }, { name: "slug", label: "Slug", type: "text", required: true, width: "third" }, { name: "group_name", label: "Group", type: "text", width: "third" },
    { name: "description", label: "Description", type: "text", width: "full" }, { name: "sort", label: "Order", type: "number", width: "third" }, { name: "visible", label: "Shown on the public page", type: "checkbox", width: "third" },
  ];
  return (
    <>
      <PageHeader title="Service status" description={`Incidents and maintenance are declared by staff; nothing here is measured automatically. ${subscribers.confirmed} confirmed email subscriber${subscribers.confirmed === 1 ? "" : "s"}. Subscribers are emailed once when an item is published and once when it is resolved.`} />
      <Section title="Declare an incident or maintenance window">
        <EntityForm area="status" path="incidents" method="POST" resetOnSave submitLabel="Create" fields={[
          { name: "title", label: "Title", type: "text", required: true, width: "half" },
          { name: "kind", label: "Type", type: "select", required: true, options: [{ value: "incident", label: "Incident" }, { value: "maintenance", label: "Planned maintenance" }], width: "third" },
          { name: "impact", label: "Overall impact", type: "select", required: true, options: ["none", "minor", "major", "critical"].map((v) => ({ value: v, label: v })), width: "third" },
          { name: "message", label: "First update (public)", type: "textarea", required: true },
          { name: "started_at", label: "Starts (maintenance window start; blank = now)", type: "datetime", width: "half" }, { name: "scheduled_end_at", label: "Scheduled end (maintenance)", type: "datetime", width: "half" },
          { name: "components", label: "Affected components", type: "rows", addLabel: "Add component", fields: [
            { name: "id", label: "Component", type: "select", required: true, options: compOptions, width: "half" },
            { name: "impact", label: "Effect", type: "select", required: true, options: ["degraded", "partial_outage", "major_outage", "maintenance", "none"].map((v) => ({ value: v, label: v.replaceAll("_", " ") })), width: "half" }] },
          { name: "publish", label: "Publish now (visible to the public and emailed to subscribers)", type: "checkbox", width: "full" },
        ]} />
      </Section>
      <Section title="Incidents and maintenance">
        <div className="flex flex-col gap-3">
          {incidents.length === 0 ? <p className="type-body-md text-ink-muted">Nothing has been declared yet.</p> : null}
          {incidents.map((i) => (
            <details key={i.id} className="rounded-lg border border-line bg-surface" data-testid="admin-incident">
              <summary className="type-label cursor-pointer px-4 py-3 text-ink">{i.title} <Status value={i.status} /> <span className="type-body-sm font-normal text-ink-muted">{i.kind} · {i.published ? "published" : "draft"} · {formatDateTime(i.started_at)}{i.subscribers_notified_at ? " · subscribers emailed" : ""}</span></summary>
              <div className="border-t border-line p-4">
                <ol className="mb-4 flex flex-col gap-2">{i.updates.map((u, k) => <li key={k} className="type-body-sm text-ink-muted"><span className="text-ink">{u.status.replaceAll("_", " ")}</span> · {formatDateTime(u.at)}<span className="block whitespace-pre-wrap">{u.body}</span></li>)}</ol>
                <EntityForm area="status" path={`incidents/${i.id}/updates`} method="POST" resetOnSave submitLabel="Post update" initial={{ status: i.kind === "maintenance" ? "in_progress" : "monitoring", published: i.published }} fields={[
                  { name: "status", label: "New status", type: "select", required: true, options: (i.kind === "maintenance" ? ["scheduled", "in_progress", "completed"] : ["investigating", "identified", "monitoring", "resolved"]).map((v) => ({ value: v, label: v.replaceAll("_", " ") })), width: "third" },
                  { name: "impact", label: "Impact", type: "select", options: ["none", "minor", "major", "critical"].map((v) => ({ value: v, label: v })), empty: "Unchanged", width: "third" },
                  { name: "published", label: "Published", type: "checkbox", width: "third" }, { name: "message", label: "Update (public)", type: "textarea", required: true }]} />
              </div>
            </details>
          ))}
        </div>
      </Section>
      <Section title="Components">
        <div className="flex flex-col gap-3">
          {components.map((c) => <details key={c.id} className="rounded-lg border border-line bg-surface"><summary className="type-label cursor-pointer px-4 py-3 text-ink">{c.name}{!c.visible ? <span className="type-body-sm ml-2 font-normal text-ink-muted">hidden</span> : null}</summary><div className="border-t border-line p-4"><EntityForm area="status" path={`components/${c.id}`} method="PUT" fields={compFields} initial={c} /></div></details>)}
          <details className="rounded-lg border border-line bg-surface"><summary className="type-label cursor-pointer px-4 py-3 text-ink">Add a component</summary><div className="border-t border-line p-4"><EntityForm area="status" path="components" method="POST" fields={compFields} initial={{ visible: true, sort: 0 }} resetOnSave submitLabel="Add component" /></div></details>
        </div>
      </Section>
    </>
  );
}
