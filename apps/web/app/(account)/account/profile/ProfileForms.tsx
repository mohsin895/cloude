"use client";
import { Button } from "@nelsis/ui";
import { FormAlert, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import type { Me } from "@/lib/auth/types";
import { resendVerificationAction, updateProfileAction } from "../actions";

export function ProfileForm({ me }: { me: Me }) {
  const [state, action] = useAction(updateProfileAction);
  return (
    <form action={action} className="grid gap-4 sm:max-w-[480px]">
      <FormAlert state={state} />
      <TextField label="Full name" name="name" defaultValue={me.name} required state={state} maxLength={120} autoComplete="name" />
      <TextField label="Phone" name="phone" type="tel" defaultValue={me.phone ?? ""} state={state} autoComplete="tel" hint="Optional. Used only to contact you about your services." />
      <TextField label="Time zone" name="timezone" defaultValue={me.timezone ?? ""} state={state} placeholder="Asia/Dhaka" hint="Times in your account are shown in this zone (IANA name)." />
      <div><SubmitButton>Save profile</SubmitButton></div>
    </form>
  );
}

export function ResendVerification() {
  const [state, action] = useAction(resendVerificationAction);
  return (
    <form action={action} className="flex flex-col gap-3">
      <FormAlert state={state} />
      <div><Button type="submit" variant="secondary" size="sm">Resend verification email</Button></div>
    </form>
  );
}
