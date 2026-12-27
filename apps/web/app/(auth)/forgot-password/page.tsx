"use client";
import Link from "next/link";
import { AuthShell } from "@/components/auth/AuthShell";
import { FormAlert, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import { forgotPasswordAction } from "../actions";

export default function ForgotPasswordPage() {
  const [state, action] = useAction(forgotPasswordAction);
  return (
    <AuthShell title="Reset your password" subtitle="We’ll email you a link to choose a new password."
      footer={<Link href="/login" className="type-label text-primary hover:underline underline-offset-4">Back to sign in</Link>}>
      <form action={action} className="flex flex-col gap-4">
        <FormAlert state={state} />
        <TextField label="Email" name="email" type="email" autoComplete="email" required state={state} autoFocus />
        <SubmitButton fullWidth>Send reset link</SubmitButton>
      </form>
    </AuthShell>
  );
}
