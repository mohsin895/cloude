import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm, type FieldDef } from "@/components/admin/EntityForm";
import { SupportNav } from "@/components/admin/SupportNav";
import { Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { SupportConfig } from "@/lib/support/staff";

export const metadata: Metadata = { title: "Support configuration" };
export const dynamic = "force-dynamic";

function Edit({ title, meta, children }: { title: string; meta?: string; children: React.ReactNode }) {
  return <details className="rounded-lg border border-line bg-surface"><summary className="type-label cursor-pointer px-4 py-3 text-ink">{title}{meta ? <span className="type-body-sm ml-2 font-normal text-ink-muted">{meta}</span> : null}</summary><div className="border-t border-line p-4">{children}</div></details>;
}

export default async function SupportConfigPage() {
  await requireStaff("support.manage");
  const r = await backend<SupportConfig>("/staff/support/config", { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const c = r.data;
  const deptOptions = c.departments.map((d) => ({ value: d.id, label: d.name }));
  const deptFields: FieldDef[] = [
    { name: "name", label: "Name", type: "text", required: true, width: "half" }, { name: "slug", label: "Slug", type: "text", required: true, width: "half", hint: "Lowercase letters, digits and dashes." },
    { name: "email", label: "Department email (optional)", type: "text", width: "half" }, { name: "sort", label: "Order", type: "number", width: "third" }, { name: "active", label: "Active", type: "checkbox", width: "third" },
    { name: "staff", label: "Agents", type: "rows", addLabel: "Add agent", hint: "Agents in a department see its tickets and chats first. Leads receive escalations.", fields: [
      { name: "id", label: "Agent", type: "select", required: true, options: c.staff.map((s) => ({ value: s.id, label: s.name })), width: "half" }, { name: "lead", label: "Team lead", type: "checkbox", width: "half" }] },
  ];
  const catFields: FieldDef[] = [
    { name: "department_id", label: "Department", type: "select", required: true, options: deptOptions, width: "third" }, { name: "name", label: "Name", type: "text", required: true, width: "third" },
    { name: "slug", label: "Slug", type: "text", required: true, width: "third" }, { name: "sort", label: "Order", type: "number", width: "third" }, { name: "active", label: "Active", type: "checkbox", width: "third" },
  ];
  const cannedFields: FieldDef[] = [
    { name: "title", label: "Title", type: "text", required: true, width: "half" }, { name: "department_id", label: "Department", type: "select", options: deptOptions, empty: "All departments", width: "half" },
    { name: "body", label: "Text", type: "textarea", required: true },
  ];
  const ruleFields: FieldDef[] = [
    { name: "kind", label: "Matches", type: "select", required: true, options: [{ value: "term", label: "Text contains" }, { value: "email", label: "Email address" }, { value: "domain", label: "Email domain" }], width: "third" },
    { name: "pattern", label: "Pattern", type: "text", required: true, width: "third" }, { name: "weight", label: "Weight (1-10)", type: "number", required: true, width: "third", hint: "Held at 4 or more, refused at 8 or more." },
    { name: "active", label: "Active", type: "checkbox", width: "third" },
  ];
  const PRIORITIES = ["urgent", "high", "normal", "low"];
  return (
    <>
      <PageHeader title="Support configuration" description="Departments, categories, response targets, canned replies and spam rules. Changes are written to the audit log." />
      <SupportNav active="/admin/support/config" canManage />
      <Section title="Response targets (SLA)" description="Minutes, counted around the clock. A ticket with no target for its priority has no deadline and is never marked breached, so set all four.">
        <div className="flex flex-col gap-3">
          {PRIORITIES.map((p) => {
            const row = c.sla_policies.find((s) => s.priority === p);
            return <Edit key={p} title={`${p[0].toUpperCase()}${p.slice(1)} priority`} meta={row ? `first reply ${row.first_response_minutes} min · resolution ${row.resolution_minutes} min` : "not configured"}>
              <EntityForm area="support" path={`sla/${p}`} method="PUT" initial={row ?? { name: `${p} priority` }} submitLabel="Save target" fields={[
                { name: "name", label: "Name", type: "text", required: true, width: "third" }, { name: "first_response_minutes", label: "First reply (minutes)", type: "number", required: true, width: "third" }, { name: "resolution_minutes", label: "Resolution (minutes)", type: "number", required: true, width: "third" }]} />
            </Edit>;
          })}
        </div>
      </Section>
      <Section title="Departments">
        <div className="flex flex-col gap-3">
          {c.departments.map((d) => <Edit key={d.id} title={d.name} meta={`${d.active ? "active" : "inactive"} · ${d.staff.length} agent${d.staff.length === 1 ? "" : "s"}`}><EntityForm area="support" path={`departments/${d.id}`} method="PUT" fields={deptFields} initial={{ ...d, staff: d.staff }} /></Edit>)}
          <Edit title="Add a department"><EntityForm area="support" path="departments" method="POST" fields={deptFields} initial={{ active: true, sort: 0 }} resetOnSave submitLabel="Add department" /></Edit>
        </div>
      </Section>
      <Section title="Categories">
        <div className="flex flex-col gap-3">
          {c.categories.map((k) => <Edit key={k.id} title={k.name} meta={`${c.departments.find((d) => d.id === k.department_id)?.name ?? ""}${k.active ? "" : " · inactive"}`}><EntityForm area="support" path={`categories/${k.id}`} method="PUT" fields={catFields} initial={k} /></Edit>)}
          <Edit title="Add a category"><EntityForm area="support" path="categories" method="POST" fields={catFields} initial={{ active: true, sort: 0 }} resetOnSave submitLabel="Add category" /></Edit>
        </div>
      </Section>
      <Section title="Canned replies">
        <div className="flex flex-col gap-3">
          {c.canned_responses.map((k) => <Edit key={k.id} title={k.title}><EntityForm area="support" path={`canned/${k.id}`} method="PUT" fields={cannedFields} initial={k} /><div className="mt-3"><ActionButton area="support" path={`canned/${k.id}`} method="DELETE" label="Delete" confirm={`Delete “${k.title}”?`} /></div></Edit>)}
          <Edit title="Add a canned reply"><EntityForm area="support" path="canned" method="POST" fields={cannedFields} resetOnSave submitLabel="Add reply" /></Edit>
        </div>
      </Section>
      <Section title="Spam rules" description="Added to the built-in checks (hidden field, form age, link counts, repeated text, throwaway email domains).">
        <div className="flex flex-col gap-3">
          {c.spam_rules.map((k) => <Edit key={k.id} title={k.pattern} meta={`${k.kind} · weight ${k.weight}${k.active ? "" : " · off"}`}><EntityForm area="support" path={`spam-rules/${k.id}`} method="PUT" fields={ruleFields} initial={k} /><div className="mt-3"><ActionButton area="support" path={`spam-rules/${k.id}`} method="DELETE" label="Delete" confirm="Delete this rule?" /></div></Edit>)}
          <Edit title="Add a rule"><EntityForm area="support" path="spam-rules" method="POST" fields={ruleFields} initial={{ active: true, weight: 4 }} resetOnSave submitLabel="Add rule" /></Edit>
        </div>
      </Section>
    </>
  );
}
