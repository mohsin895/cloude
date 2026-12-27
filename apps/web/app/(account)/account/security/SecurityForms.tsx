"use client";
import * as React from "react";
import { Badge, Button } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { CodeField, FormAlert, PasswordField, SubmitButton, useAction } from "@/components/auth/FormBits";
import type { FormState } from "@/lib/auth/form";
import type { MfaStatus, SocialAccounts } from "@/lib/auth/types";
import { changePasswordAction, confirmMfaAction, disableMfaAction, regenerateRecoveryCodesAction, startMfaSetupAction, unlinkSocialAction } from "../actions";

export function PasswordForm({ hasPassword }: { hasPassword: boolean }) {
  const [state, action] = useAction(changePasswordAction);
  const formRef = React.useRef<HTMLFormElement>(null);
  React.useEffect(() => { if (state.status === "ok") formRef.current?.reset(); }, [state]);
  return (
    <form ref={formRef} action={action} className="grid gap-4 sm:max-w-[420px]">
      <FormAlert state={state} />
      {hasPassword ? <PasswordField label="Current password" name="current_password" state={state} /> : <Notice tone="info">Your account uses social sign-in. Add a password to also sign in with your email.</Notice>}
      <PasswordField label="New password" name="password" autoComplete="new-password" state={state} hint="At least 12 characters with upper- and lower-case letters and a number." />
      <PasswordField label="Confirm new password" name="password_confirmation" autoComplete="new-password" state={state} />
      <div><SubmitButton>{hasPassword ? "Change password" : "Add password"}</SubmitButton></div>
      {hasPassword ? <p className="type-body-sm text-ink-muted">Changing your password signs you out on every other device.</p> : null}
    </form>
  );
}

export function RecoveryCodes({ codes }: { codes: string[] }) {
  const text = codes.join("\n");
  const [copied, setCopied] = React.useState(false);
  return (
    <div className="rounded-lg border border-warning/30 bg-warning-soft p-4">
      <p className="type-label text-ink">Save your recovery codes</p>
      <p className="type-body-sm mt-1 text-ink-muted">Each code signs you in once if you lose your phone. Store them in a password manager. They won’t be shown again.</p>
      <ul className="type-mono-md mt-3 grid grid-cols-2 gap-x-6 gap-y-1 text-ink" aria-label="Recovery codes" data-testid="recovery-codes">
        {codes.map((c) => <li key={c}>{c}</li>)}
      </ul>
      <div className="mt-3 flex gap-2">
        <Button size="sm" variant="secondary" onClick={() => navigator.clipboard.writeText(text).then(() => setCopied(true))}>{copied ? "Copied" : "Copy codes"}</Button>
        <a className="type-label inline-flex h-8 items-center rounded-sm px-3 text-primary hover:underline" download="nelsis-cloud-recovery-codes.txt" href={`data:text/plain;charset=utf-8,${encodeURIComponent(text + "\n")}`}>Download .txt</a>
      </div>
    </div>
  );
}

export function MfaManager({ status }: { status: MfaStatus }) {
  const [setup, setSetup] = React.useState<FormState>({ status: "idle" });
  const [starting, startTransition] = React.useTransition();
  const [confirm, confirmAction] = useAction(confirmMfaAction);
  const [disable, disableAction] = useAction(disableMfaAction);
  const [regen, regenAction] = useAction(regenerateRecoveryCodesAction);
  const codes = (confirm.data?.recovery_codes ?? regen.data?.recovery_codes) as string[] | undefined;

  if (codes) {
    return <div className="flex flex-col gap-4"><FormAlert state={confirm.status === "ok" ? confirm : regen} /><RecoveryCodes codes={codes} /></div>;
  }

  if (!status.enabled) {
    if (setup.status === "ok" && setup.data) {
      return (
        <div className="grid gap-6 sm:grid-cols-[auto_1fr]">
          <div className="size-44 rounded-lg border border-line bg-white p-2 [&_svg]:size-full" aria-label="QR code for your authenticator app" role="img" dangerouslySetInnerHTML={{ __html: String(setup.data.qr) }} />
          <form action={confirmAction} className="flex flex-col gap-4">
            <ol className="type-body-sm list-decimal pl-5 text-ink-muted">
              <li>Scan the QR code with an authenticator app (Google Authenticator, 1Password, Authy, Microsoft Authenticator).</li>
              <li>Or enter this key manually: <code className="type-mono-sm break-all text-ink" data-testid="mfa-secret">{String(setup.data.secret)}</code></li>
              <li>Enter the 6-digit code the app shows.</li>
            </ol>
            <FormAlert state={confirm} />
            <CodeField state={confirm} />
            <div><SubmitButton>Turn on two-factor authentication</SubmitButton></div>
          </form>
        </div>
      );
    }
    return (
      <div className="flex flex-col gap-3">
        <FormAlert state={setup} />
        <p className="type-body-sm text-ink-muted">Protect your account with a code from your phone in addition to your password.</p>
        <div><Button loading={starting} onClick={() => startTransition(async () => setSetup(await startMfaSetupAction()))}>Set up two-factor authentication</Button></div>
      </div>
    );
  }

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-wrap items-center gap-3">
        <Badge tone="success" dot>On</Badge>
        <span className="type-body-sm text-ink-muted">{status.recovery_codes_remaining} recovery code{status.recovery_codes_remaining === 1 ? "" : "s"} left</span>
        {status.recovery_codes_remaining <= 2 ? <Badge tone="warning">Generate new codes</Badge> : null}
      </div>
      <details className="rounded-lg border border-line p-4">
        <summary className="type-label cursor-pointer text-ink">Generate new recovery codes</summary>
        <form action={regenAction} className="mt-4 grid gap-4 sm:max-w-[360px]">
          <FormAlert state={regen} />
          <CodeField state={regen} autoFocus={false} />
          <div><SubmitButton variant="secondary">Generate new codes</SubmitButton></div>
        </form>
      </details>
      {!status.required ? (
        <details className="rounded-lg border border-line p-4">
          <summary className="type-label cursor-pointer text-danger">Turn off two-factor authentication</summary>
          <form action={disableAction} className="mt-4 grid gap-4 sm:max-w-[360px]">
            <FormAlert state={disable} />
            <PasswordField label="Password" name="password" state={disable} />
            <CodeField state={disable} autoFocus={false} />
            <div><SubmitButton variant="danger">Turn off</SubmitButton></div>
          </form>
        </details>
      ) : null}
    </div>
  );
}

export function SocialManager({ accounts }: { accounts: SocialAccounts }) {
  const [state, action] = useAction(unlinkSocialAction);
  const linked = new Map(accounts.linked.map((a) => [a.provider, a]));
  if (accounts.available.length === 0 && accounts.linked.length === 0) return <p className="type-body-sm text-ink-muted">Social sign-in isn’t available yet.</p>;
  return (
    <div className="flex flex-col gap-3">
      <FormAlert state={state} />
      <ul className="divide-y divide-line rounded-lg border border-line">
        {[...new Set([...accounts.available.map((p) => p.id), ...accounts.linked.map((a) => a.provider)])].map((id) => {
          const a = linked.get(id);
          const name = accounts.available.find((p) => p.id === id)?.name ?? id;
          return (
            <li key={id} className="flex flex-wrap items-center justify-between gap-3 p-4">
              <div>
                <p className="type-label text-ink">{name}</p>
                <p className="type-body-sm text-ink-muted">{a ? `Linked${a.email ? ` · ${a.email}` : ""}` : "Not linked"}</p>
              </div>
              {a ? (
                <form action={action}><input type="hidden" name="id" value={a.id} /><SubmitButton size="sm" variant="secondary">Unlink</SubmitButton></form>
              ) : (
                <a href={`/auth/social/${id}/start?intent=link`} className="type-label inline-flex h-8 items-center rounded-sm border border-line-strong px-3 text-ink hover:bg-surface-sunken">Link {name}</a>
              )}
            </li>
          );
        })}
      </ul>
    </div>
  );
}
