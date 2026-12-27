"use client";
import * as React from "react";
import { Field, Input, Select, Textarea } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { AttachmentPicker } from "@/components/support/AttachmentPicker";
import type { Department } from "@/lib/portal/types";
import { createTicketAction } from "../../portal-actions";

export function NewTicketForm({ departments, services, service }: { departments: Department[]; services: { id: string; name: string }[]; service?: string }) {
  const [state, action] = useAction(createTicketAction);
  const err = (k: string) => state.fieldErrors?.[k];
  const d = (state.data ?? {}) as Record<string, string | undefined>;
  const [dept, setDept] = React.useState(d.department_id ?? departments[0]?.id ?? "");
  const categories = departments.find((x) => x.id === dept)?.categories ?? [];
  return (
    <form action={action} key={String(d.at ?? "new")} className="flex max-w-2xl flex-col gap-4">
      <Field label="Subject" error={err("subject")} required><Input name="subject" defaultValue={d.subject} required minLength={4} maxLength={200} placeholder="A short summary of the problem" /></Field>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Department" error={err("department_id")} required><Select name="department_id" value={dept} onChange={(e) => setDept(e.currentTarget.value)} required>{departments.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</Select></Field>
        <Field label="Category" error={err("category_id")} hint="Helps us route it to the right person."><Select name="category_id" defaultValue={d.category_id ?? ""} key={dept}><option value="">Not sure</option>{categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></Field>
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Priority" error={err("priority")} hint="Urgent is for outages affecting production."><Select name="priority" defaultValue={d.priority ?? "normal"}><option value="low">Low</option><option value="normal">Normal</option><option value="high">High</option><option value="urgent">Urgent</option></Select></Field>
        {services.length ? (
          <Field label="Related service (optional)" error={err("service_id")}><Select name="service_id" defaultValue={d.service_id ?? service ?? ""}><option value="">None</option>{services.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</Select></Field>
        ) : null}
      </div>
      <Field label="Message" error={err("message")} required hint="Include what you expected, what happened and any error messages. Never send passwords."><Textarea name="message" defaultValue={d.message} rows={8} required minLength={10} maxLength={20000} /></Field>
      <AttachmentPicker error={err("files")} />
      <FormAlert state={state} />
      <div><SubmitButton>Open ticket</SubmitButton></div>
    </form>
  );
}
