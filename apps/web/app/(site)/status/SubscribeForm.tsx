"use client";
import { Field, Input } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { subscribeStatusAction } from "./actions";

export function SubscribeForm() {
  const [state, action] = useAction(subscribeStatusAction);
  return (
    <form action={action} className="flex max-w-md flex-col gap-3">
      <Field label="Email address" error={state.fieldErrors?.email} hint="We email once when an incident or maintenance window is published and once when it ends. You confirm first, and every email has an unsubscribe link."><Input name="email" type="email" required autoComplete="email" maxLength={320} /></Field>
      <FormAlert state={state} />
      <div><SubmitButton>Subscribe to updates</SubmitButton></div>
    </form>
  );
}
