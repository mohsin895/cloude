"use client";
import * as React from "react";
import { Alert, Button, Field, Input, Select, Textarea } from "@nelsis/ui";
import { submitContact, type ContactState } from "@/app/actions";

const topics = [
  ["sales", "Sales and plans"], ["enterprise", "Enterprise solutions"], ["support", "Technical support"],
  ["billing", "Billing"], ["partnership", "Partnerships and reselling"], ["abuse", "Report abuse"],
] as const;

export function ContactForm({ defaultTopic = "sales", spec, submitLabel = "Send message", messageLabel = "How can we help?" }: { defaultTopic?: string; spec?: React.ReactNode; submitLabel?: string; messageLabel?: string }) {
  const [state, action, pending] = React.useActionState<ContactState, FormData>(submitContact, { status: "idle" });
  const [started] = React.useState(() => Date.now());
  const fe = state.fieldErrors ?? {};

  if (state.status === "ok") {
    return (
      <Alert tone="success" title={state.message ?? "Message sent"}>
        {state.reference ? <>Your reference is <span className="type-mono-sm">{state.reference}</span>. </> : null}We usually reply within one business day.
      </Alert>
    );
  }
  return (
    <form action={action} noValidate className="flex flex-col gap-5">
      {state.status === "error" && state.message ? <Alert tone="danger" title={state.message} /> : null}
      <input type="hidden" name="started" value={started} />
      <div aria-hidden="true" className="absolute left-[-9999px] h-0 w-0 overflow-hidden">
        <label>Website <input type="text" name="website" tabIndex={-1} autoComplete="off" /></label>
      </div>
      <div className="grid gap-5 sm:grid-cols-2">
        <Field label="Your name" required error={fe.name}><Input name="name" autoComplete="name" /></Field>
        <Field label="Work email" required error={fe.email}><Input name="email" type="email" autoComplete="email" /></Field>
        <Field label="Company" hint="Optional"><Input name="company" autoComplete="organization" /></Field>
        <Field label="Topic" error={fe.topic}>
          <Select name="topic" defaultValue={defaultTopic}>{topics.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</Select>
        </Field>
      </div>
      {spec}
      <Field label={messageLabel} required error={fe.message}><Textarea name="message" rows={5} maxLength={5000} /></Field>
      <p className="type-body-sm text-ink-muted">We use your details only to answer this request. See our <a href="/legal/privacy-policy" className="text-primary underline underline-offset-4">Privacy Policy</a>.</p>
      <Button type="submit" size="lg" loading={pending} className="self-start">{submitLabel}</Button>
    </form>
  );
}
