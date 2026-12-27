"use client";
import Link from "next/link";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { verifyEmailAction } from "../actions";

export function VerifyEmailForm({ params }: { params: Record<string, string> }) {
  const [state, action] = useAction(verifyEmailAction);
  if (state.status === "ok") {
    return (<div className="flex flex-col gap-4"><FormAlert state={state} /><Link href="/account" className="type-label text-primary hover:underline underline-offset-4">Go to your account →</Link></div>);
  }
  return (
    <form action={action} className="flex flex-col gap-4">
      <FormAlert state={state} />
      {Object.entries(params).map(([k, v]) => <input key={k} type="hidden" name={k} value={v} />)}
      <SubmitButton fullWidth>Confirm my email address</SubmitButton>
    </form>
  );
}
