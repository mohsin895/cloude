"use client";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { acceptInvitationAction } from "../actions";

export function AcceptForm({ token, organization }: { token: string; organization: string }) {
  const [state, action] = useAction(acceptInvitationAction);
  return (
    <form action={action} className="flex flex-col gap-4">
      <FormAlert state={state} />
      <input type="hidden" name="token" value={token} />
      <SubmitButton fullWidth>Join {organization}</SubmitButton>
    </form>
  );
}
