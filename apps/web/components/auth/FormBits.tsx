"use client";
import * as React from "react";
import { useFormStatus } from "react-dom";
import { Button, Checkbox, Field, Input, type ButtonProps } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import type { FormState } from "@/lib/auth/form";

/* Small building blocks shared by every account form. Forms post to Server Actions, so they work
   without JavaScript; with JavaScript, the submit button shows progress and errors render inline. */

export function SubmitButton({ children, pendingLabel, ...props }: ButtonProps & { pendingLabel?: string }) {
  const { pending } = useFormStatus();
  return (
    <Button type="submit" loading={pending} aria-label={pending && pendingLabel ? pendingLabel : undefined} {...props}>
      {children}
    </Button>
  );
}

export function FormAlert({ state, success }: { state: FormState; success?: React.ReactNode }) {
  if (state.status === "error" && state.message) return <Notice tone="danger">{state.message}</Notice>;
  if (state.status === "ok" && (state.message || success)) return <Notice tone="success">{state.message ?? success}</Notice>;
  return null;
}

type TextFieldProps = Omit<React.InputHTMLAttributes<HTMLInputElement>, "size"> & { label: string; name: string; hint?: string; state?: FormState; error?: string };

export function TextField({ label, name, hint, state, error, required, ...props }: TextFieldProps) {
  return (
    <Field label={label} hint={hint} error={error ?? state?.fieldErrors?.[name]} required={required}>
      <Input name={name} required={required} {...props} />
    </Field>
  );
}

export function CheckField({ name, label, description, defaultChecked }: { name: string; label: string; description?: string; defaultChecked?: boolean }) {
  return <Checkbox name={name} value="1" label={label} description={description} defaultChecked={defaultChecked} />;
}

/** Password input with a show/hide toggle. */
export function PasswordField({ label, name, state, hint, autoComplete = "current-password", required = true }: { label: string; name: string; state?: FormState; hint?: string; autoComplete?: string; required?: boolean }) {
  const [show, setShow] = React.useState(false);
  return (
    <Field label={label} hint={hint} error={state?.fieldErrors?.[name]} required={required}>
      <div className="relative">
        <Input name={name} type={show ? "text" : "password"} autoComplete={autoComplete} required={required} maxLength={200} className="pr-16" />
        <button type="button" onClick={() => setShow((s) => !s)} className="type-label absolute inset-y-0 right-2 my-auto h-7 rounded-sm px-2 text-ink-muted hover:text-ink" aria-pressed={show} aria-label={show ? `Hide ${label.toLowerCase()}` : `Show ${label.toLowerCase()}`}>
          {show ? "Hide" : "Show"}
        </button>
      </div>
    </Field>
  );
}

/** Six-digit one-time code input (numeric keyboard on phones, autofill from authenticator apps). */
export function CodeField({ name = "code", label = "Verification code", state, autoFocus = true }: { name?: string; label?: string; state?: FormState; autoFocus?: boolean }) {
  return (
    <Field label={label} error={state?.fieldErrors?.[name]} required hint="The 6-digit code from your authenticator app.">
      <Input name={name} inputMode="numeric" autoComplete="one-time-code" pattern="[0-9 ]{6,7}" maxLength={7} required autoFocus={autoFocus} className="max-w-[14rem] font-mono tracking-[0.3em]" />
    </Field>
  );
}

export function useAction(action: (s: FormState, f: FormData) => Promise<FormState>, initial: FormState = { status: "idle" }) {
  return React.useActionState(action, initial);
}
