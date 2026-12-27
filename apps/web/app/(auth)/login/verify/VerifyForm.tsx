"use client";
import * as React from "react";
import { Button, Field, Input } from "@nelsis/ui";
import { CheckField, CodeField, FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { mfaAction } from "../../actions";

export function VerifyForm({ next }: { next: string }) {
  const [state, action] = useAction(mfaAction);
  const [mode, setMode] = React.useState<"totp" | "recovery">("totp");
  return (
    <form action={action} className="flex flex-col gap-4">
      <FormAlert state={state} />
      <input type="hidden" name="next" value={next} />
      <input type="hidden" name="mode" value={mode} />
      {mode === "totp" ? (
        <>
          <CodeField state={state} />
          <CheckField name="trust_device" label="Trust this browser for 30 days" description="You won’t be asked for a code here again until then. Don’t use this on shared computers." />
        </>
      ) : (
        <Field label="Recovery code" hint="One of the codes you saved when you turned on two-factor authentication. Each code works once." required error={state.fieldErrors?.recovery_code}>
          <Input name="recovery_code" autoComplete="off" required autoFocus className="font-mono" placeholder="xxxxx-xxxxx" />
        </Field>
      )}
      <SubmitButton fullWidth>Verify</SubmitButton>
      <Button variant="link" onClick={() => setMode((m) => (m === "totp" ? "recovery" : "totp"))}>
        {mode === "totp" ? "Use a recovery code instead" : "Use my authenticator app"}
      </Button>
    </form>
  );
}
