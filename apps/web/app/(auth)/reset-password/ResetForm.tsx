"use client";
import { FormAlert, PasswordField, SubmitButton, useAction } from "@/components/auth/FormBits";
import { resetPasswordAction } from "../actions";

export function ResetForm({ token, email, action: actionFn = resetPasswordAction }: { token: string; email: string; action?: typeof resetPasswordAction }) {
  const [state, action] = useAction(actionFn);
  return (
    <form action={action} className="flex flex-col gap-4">
      <FormAlert state={state} />
      <input type="hidden" name="token" value={token} />
      <input type="hidden" name="email" value={email} />
      <p className="type-body-sm text-ink-muted">Account: <span className="text-ink">{email}</span></p>
      <PasswordField label="New password" name="password" autoComplete="new-password" state={state} hint="At least 12 characters with upper- and lower-case letters and a number." />
      <PasswordField label="Confirm new password" name="password_confirmation" autoComplete="new-password" state={state} />
      <SubmitButton fullWidth>Save new password</SubmitButton>
    </form>
  );
}
