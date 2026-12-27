"use client";
import { FormAlert, PasswordField, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import { blockIpAction, staffChangePasswordAction } from "../../actions";

export function StaffPasswordForm() {
  const [state, action] = useAction(staffChangePasswordAction);
  return (
    <form action={action} className="grid gap-4 sm:max-w-[420px]">
      <FormAlert state={state} />
      <PasswordField label="Current password" name="current_password" state={state} />
      <PasswordField label="New password" name="password" autoComplete="new-password" state={state} />
      <PasswordField label="Confirm new password" name="password_confirmation" autoComplete="new-password" state={state} />
      <div><SubmitButton>Change password</SubmitButton></div>
    </form>
  );
}

export function BlockIpForm() {
  const [state, action] = useAction(blockIpAction);
  return (
    <form action={action} className="grid gap-4 sm:grid-cols-[200px_1fr_auto] sm:items-end">
      <div className="sm:col-span-3"><FormAlert state={state} /></div>
      <TextField label="IP or CIDR" name="cidr" required placeholder="203.0.113.0/24" state={state} />
      <TextField label="Reason" name="reason" required maxLength={300} state={state} />
      <SubmitButton>Block</SubmitButton>
    </form>
  );
}
