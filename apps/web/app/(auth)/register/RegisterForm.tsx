"use client";
import Link from "next/link";
import { CheckField, FormAlert, PasswordField, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import { registerAction } from "../actions";

export function RegisterForm({ next, email }: { next?: string; email?: string }) {
  const [state, action] = useAction(registerAction);
  return (
    <form action={action} className="flex flex-col gap-4" noValidate>
      <FormAlert state={state} />
      {next ? <input type="hidden" name="next" value={next} /> : null}
      <TextField label="Full name" name="name" autoComplete="name" required state={state} maxLength={120} />
      <TextField label="Email" name="email" type="email" autoComplete="email" required state={state} defaultValue={email} />
      <TextField label="Company" name="company" autoComplete="organization" hint="Optional. Used as your organisation’s name; you can change it later." state={state} maxLength={160} />
      <PasswordField label="Password" name="password" autoComplete="new-password" state={state} hint="At least 12 characters with upper- and lower-case letters and a number." />
      <div className="flex flex-col gap-2">
        <CheckField name="accept_terms" label="I agree to the Terms of Service and Privacy Policy" />
        {state.fieldErrors?.accept_terms ? <p className="type-body-sm text-danger">You need to accept the terms to create an account.</p> : null}
        <p className="type-body-sm text-ink-muted">Read the <Link className="text-primary underline underline-offset-4" href="/legal/terms-of-service">Terms</Link> and <Link className="text-primary underline underline-offset-4" href="/legal/privacy-policy">Privacy Policy</Link>.</p>
        <CheckField name="marketing_consent" label="Email me product news and offers (optional)" />
      </div>
      <SubmitButton fullWidth>Create account</SubmitButton>
    </form>
  );
}
