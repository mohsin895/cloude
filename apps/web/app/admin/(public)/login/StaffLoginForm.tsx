"use client";
import { FormAlert, PasswordField, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import { staffLoginAction } from "../../actions";

export function StaffLoginForm() {
  const [state, action] = useAction(staffLoginAction);
  return (
    <form action={action} className="flex flex-col gap-4">
      <FormAlert state={state} />
      <TextField label="Work email" name="email" type="email" autoComplete="username" required state={state} autoFocus />
      <PasswordField label="Password" name="password" state={state} />
      <SubmitButton fullWidth>Continue</SubmitButton>
    </form>
  );
}
