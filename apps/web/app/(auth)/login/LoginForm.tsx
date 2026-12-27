"use client";
import Link from "next/link";
import { CheckField, FormAlert, PasswordField, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import { loginAction } from "../actions";

export function LoginForm({ next }: { next: string }) {
  const [state, action] = useAction(loginAction);
  return (
    <form action={action} className="flex flex-col gap-4" noValidate>
      <FormAlert state={state} />
      <input type="hidden" name="next" value={next} />
      <TextField label="Email" name="email" type="email" autoComplete="username" required state={state} autoFocus />
      <PasswordField label="Password" name="password" state={state} />
      <div className="flex items-center justify-between gap-4">
        <CheckField name="remember" label="Keep me signed in for 30 days" />
        <Link href="/forgot-password" className="type-label shrink-0 text-primary hover:underline underline-offset-4">Forgot password?</Link>
      </div>
      <SubmitButton fullWidth>Sign in</SubmitButton>
    </form>
  );
}
