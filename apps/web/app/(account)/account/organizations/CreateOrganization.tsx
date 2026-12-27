"use client";
import { Field, Select } from "@nelsis/ui";
import { FormAlert, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import { createOrganizationAction } from "../actions";

export function CreateOrganization() {
  const [state, action] = useAction(createOrganizationAction);
  return (
    <form action={action} className="grid gap-4 sm:grid-cols-[1fr_160px_auto] sm:items-end">
      <div className="sm:col-span-3"><FormAlert state={state} /></div>
      <TextField label="Organisation name" name="name" required minLength={2} maxLength={160} state={state} />
      <Field label="Billing currency"><Select name="default_currency" defaultValue="BDT"><option value="BDT">BDT</option><option value="USD">USD</option></Select></Field>
      <SubmitButton>Create</SubmitButton>
    </form>
  );
}
