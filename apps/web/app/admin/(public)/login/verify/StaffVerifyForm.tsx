"use client";
import * as React from "react";
import { Button, Field, Input } from "@nelsis/ui";
import { CodeField, FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { staffMfaAction } from "../../../actions";

export function StaffVerifyForm() {
  const [state, action] = useAction(staffMfaAction);
  const [mode, setMode] = React.useState<"totp" | "recovery">("totp");
  return (
    <form action={action} className="flex flex-col gap-4">
      <FormAlert state={state} />
      <input type="hidden" name="mode" value={mode} />
      {mode === "totp" ? <CodeField state={state} /> : (
        <Field label="Recovery code" required><Input name="recovery_code" autoComplete="off" required autoFocus className="font-mono" /></Field>
      )}
      <SubmitButton fullWidth>Verify</SubmitButton>
      <Button variant="link" onClick={() => setMode((m) => (m === "totp" ? "recovery" : "totp"))}>{mode === "totp" ? "Use a recovery code" : "Use my authenticator app"}</Button>
    </form>
  );
}
