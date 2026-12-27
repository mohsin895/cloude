"use client";
import * as React from "react";
import Link from "next/link";
import { Button, buttonVariants } from "@nelsis/ui";
import { CodeField, FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import type { FormState } from "@/lib/auth/form";
import { RecoveryCodes } from "@/app/(account)/account/security/SecurityForms";
import { staffEnrolConfirmAction, staffEnrolStartAction } from "../../actions";

export function EnrolForm() {
  const [setup, setSetup] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const [confirm, confirmAction] = useAction(staffEnrolConfirmAction);
  const codes = confirm.data?.recovery_codes as string[] | undefined;

  if (codes) {
    return (
      <div className="flex flex-col gap-4">
        <FormAlert state={confirm} />
        <RecoveryCodes codes={codes} />
        <Link href="/admin/login?enrolled=1" className={buttonVariants({ fullWidth: true })}>I’ve saved my codes, continue to sign in</Link>
      </div>
    );
  }
  if (setup.status !== "ok") {
    return (
      <div className="flex flex-col gap-4">
        <FormAlert state={setup} />
        <p className="type-body-md text-ink-muted">Staff accounts must use two-factor authentication. You’ll need an authenticator app on your phone.</p>
        <Button fullWidth loading={pending} onClick={() => start(async () => setSetup(await staffEnrolStartAction()))}>Begin setup</Button>
      </div>
    );
  }
  return (
    <form action={confirmAction} className="flex flex-col gap-4">
      <div className="mx-auto size-44 rounded-lg border border-line bg-white p-2 [&_svg]:size-full" role="img" aria-label="QR code for your authenticator app" dangerouslySetInnerHTML={{ __html: String(setup.data?.qr) }} />
      <p className="type-body-sm text-ink-muted">Can’t scan? Enter this key: <code className="type-mono-sm break-all text-ink" data-testid="mfa-secret">{String(setup.data?.secret)}</code></p>
      <FormAlert state={confirm} />
      <CodeField state={confirm} />
      <SubmitButton fullWidth>Confirm and turn on</SubmitButton>
    </form>
  );
}
