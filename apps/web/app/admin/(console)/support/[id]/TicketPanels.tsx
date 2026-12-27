"use client";
import * as React from "react";
import { Checkbox, Field, Select, Textarea } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { EntityForm } from "@/components/admin/EntityForm";
import { AttachmentPicker } from "@/components/support/AttachmentPicker";
import { staffReplyAction } from "../actions";

export function StaffReplyForm({ ticketId, canned }: { ticketId: string; canned: { id: string; title: string; body: string }[] }) {
  const [state, action] = useAction(staffReplyAction);
  const [text, setText] = React.useState("");
  const [internal, setInternal] = React.useState(false);
  React.useEffect(() => { if (state.status === "ok") setText(""); }, [state]);
  return (
    <form action={action} className="flex flex-col gap-3" data-testid="staff-reply">
      <input type="hidden" name="ticket" value={ticketId} />
      {canned.length ? (
        <Field label="Canned reply"><Select aria-label="Insert a canned reply" defaultValue="" onChange={(e) => { const c = canned.find((x) => x.id === e.currentTarget.value); if (c) setText((t) => (t ? t + "\n\n" : "") + c.body); e.currentTarget.value = ""; }}>
          <option value="">Insert…</option>{canned.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}</Select></Field>
      ) : null}
      <Field label={internal ? "Internal note (never shown to the customer)" : "Reply to customer"} error={state.fieldErrors?.message} required>
        <Textarea name="message" value={text} onChange={(e) => setText(e.currentTarget.value)} rows={6} required maxLength={20000} />
      </Field>
      <Checkbox name="internal" value="1" label="Internal note: only staff can see this" checked={internal} onChange={(e) => setInternal(e.currentTarget.checked)} />
      <AttachmentPicker error={state.fieldErrors?.files} />
      <FormAlert state={state} />
      <div><SubmitButton>{internal ? "Add note" : "Send reply"}</SubmitButton></div>
    </form>
  );
}

export function TicketControls({ ticket, staff, departments, categories, full }: {
  /** Departments, categories and the staff list are only available to managers. */
  full: boolean;
  ticket: { id: string; status: string; priority: string; assigned_to: string | null; department_id: string; category_id: string | null; escalation_level: number; is_spam: boolean };
  staff: { id: string; name: string }[]; departments: { id: string; name: string }[]; categories: { id: string; name: string; department_id: string }[];
}) {
  const opts = (xs: string[]) => xs.map((v) => ({ value: v, label: v.replaceAll("_", " ") }));
  return (
    <div className="flex flex-col gap-6">
      <EntityForm area="support" path={`tickets/${ticket.id}`} method="PATCH" submitLabel="Update ticket" initial={{ status: ticket.status, priority: ticket.priority, assigned_to: ticket.assigned_to ?? "", department_id: ticket.department_id, category_id: ticket.category_id ?? "" }} fields={[
        { name: "status", label: "Status", type: "select", required: true, options: opts(["open", "awaiting_staff", "awaiting_customer", "on_hold", "resolved", "closed"]), width: "half" },
        { name: "priority", label: "Priority", type: "select", required: true, options: opts(["low", "normal", "high", "urgent"]), width: "half" },
        ...(!full ? [] : [{ name: "assigned_to", label: "Assignee", type: "select" as const, options: staff.map((s) => ({ value: s.id, label: s.name })), empty: "Unassigned", width: "half" as const },
        { name: "department_id", label: "Department", type: "select" as const, required: true, options: departments.map((d) => ({ value: d.id, label: d.name })), width: "half" as const },
        { name: "category_id", label: "Category", type: "select" as const, options: categories.filter((c) => c.department_id === ticket.department_id).map((c) => ({ value: c.id, label: c.name })), empty: "None", width: "full" as const }]),
      ]} />
      <div>
        <h3 className="type-label mb-2 text-ink">Escalate</h3>
        <EntityForm area="support" path={`tickets/${ticket.id}/escalate`} method="POST" submitLabel="Escalate" resetOnSave fields={[
          { name: "level", label: "Level", type: "select", options: [{ value: "1", label: "1 · Team lead" }, { value: "2", label: "2 · Manager" }, { value: "3", label: "3 · Urgent incident" }], required: true, width: "half", hint: `Currently level ${ticket.escalation_level}. You can only raise it.` },
          { name: "reason", label: "Reason", type: "text", required: true, width: "full" },
        ]} />
      </div>
    </div>
  );
}
