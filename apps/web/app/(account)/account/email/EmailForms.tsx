"use client";
import * as React from "react";
import { Field, Select, Textarea } from "@nelsis/ui";
import { CheckField, FormAlert, PasswordField, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import {
  addDomainAction, checkDnsAction, createMailboxAction, deleteDomainAction, deleteMailboxAction, dmarcAction, migrationAction, mxModeAction, passwordAction, publishDnsAction,
  quotaAction, removeMigrationAction, restoreMxAction, spamAction, suspendAction,
} from "@/lib/email/actions";

/* Forms for business email. Passwords are typed by the customer and sent once; nothing here ever receives one back. */

const Hidden = ({ name, value }: { name: string; value: string }) => <input type="hidden" name={name} value={value} />;

export function AddDomainForm({ serviceId, disabled }: { serviceId: string; disabled?: string }) {
  const [state, action] = useAction(addDomainAction);
  return (
    <form action={action} className="flex flex-col gap-3" data-testid="add-mail-domain">
      <Hidden name="service" value={serviceId} />
      <TextField label="Domain" name="domain" placeholder="example.com" hint="A domain you own. We ask you to prove it with a DNS record before anything is created." state={state} required disabled={Boolean(disabled)} autoComplete="off" spellCheck={false} />
      {disabled ? <p className="type-body-sm text-warning">{disabled}</p> : null}
      <div><SubmitButton disabled={Boolean(disabled)}>Add domain</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function CheckDnsForm({ domainId }: { domainId: string }) {
  const [state, action] = useAction(checkDnsAction);
  return (
    <form action={action} className="flex flex-col gap-2">
      <Hidden name="domain" value={domainId} />
      <div><SubmitButton variant="secondary">Check now</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function PublishDnsForm({ domainId, includeMx }: { domainId: string; includeMx: boolean }) {
  const [state, action] = useAction(publishDnsAction);
  return (
    <form action={action} className="flex flex-col gap-3">
      <Hidden name="domain" value={domainId} />
      <Hidden name="include_mx" value={includeMx ? "1" : "0"} />
      <CheckField name="replace" label="Replace existing records" description="Off by default: records you already have at these names are left alone and reported." />
      <div><SubmitButton variant="secondary">Add the records for me</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function RestoreMxForm({ domainId }: { domainId: string }) {
  const [state, action] = useAction(restoreMxAction);
  return (
    <form action={action} className="flex flex-col gap-2" onSubmit={(e) => { if (!window.confirm("Put your earlier MX records back? Mail will go to your previous provider again.")) e.preventDefault(); }}>
      <Hidden name="domain" value={domainId} />
      <div><SubmitButton variant="secondary">Restore earlier MX records</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function MxModeForm({ domainId, mode }: { domainId: string; mode: "hosted" | "external" }) {
  const [state, action] = useAction(mxModeAction);
  return (
    <form action={action} className="flex flex-col gap-3">
      <Hidden name="domain" value={domainId} />
      <Field label="Where does incoming mail for this domain go?" hint="Choose “Elsewhere” while you are still moving mail across, so MX checks do not flag your current provider as wrong.">
        <Select name="mode" defaultValue={mode}><option value="hosted">To NELSIS mailboxes</option><option value="external">Elsewhere (for now)</option></Select>
      </Field>
      <div><SubmitButton variant="secondary">Save</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function DmarcForm({ domainId, policy, report }: { domainId: string; policy: string; report: string | null }) {
  const [state, action] = useAction(dmarcAction);
  return (
    <form action={action} className="flex flex-col gap-3">
      <Hidden name="domain" value={domainId} />
      <Field label="DMARC policy" hint="Start with “none”, read the reports, then move to quarantine and reject once your legitimate mail passes.">
        <Select name="policy" defaultValue={policy || "none"}><option value="none">None: monitor only</option><option value="quarantine">Quarantine: treat failures as suspicious</option><option value="reject">Reject: refuse failures</option></Select>
      </Field>
      <TextField label="Report address" name="report_address" type="email" defaultValue={report ?? ""} hint="Optional. Aggregate reports are sent here." state={state} />
      <div><SubmitButton variant="secondary">Save DMARC settings</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function SpamForm({ domainId, level, phishing, allow, block }: { domainId: string; level: string; phishing: boolean; allow: string[]; block: string[] }) {
  const [state, action] = useAction(spamAction);
  return (
    <form action={action} className="flex flex-col gap-3">
      <Hidden name="domain" value={domainId} />
      <Field label="Spam filtering" hint="Stricter settings catch more spam and are more likely to hold a legitimate message.">
        <Select name="spam_level" defaultValue={level}><option value="relaxed">Relaxed</option><option value="balanced">Balanced (recommended)</option><option value="strict">Strict</option></Select>
      </Field>
      <input type="hidden" name="phishing_protection" value="0" />
      <CheckField name="phishing_protection" label="Anti-phishing protection" description="Applies a lower rejection threshold to mail that looks like phishing: forged senders, look-alike links and failed authentication." defaultChecked={phishing} />
      <Field label="Always allow these senders" hint="Addresses or domains, separated by spaces or commas."><Textarea name="allow_senders" rows={3} defaultValue={allow.join("\n")} spellCheck={false} className="font-mono" /></Field>
      <Field label="Always block these senders" hint="Addresses or domains."><Textarea name="block_senders" rows={3} defaultValue={block.join("\n")} spellCheck={false} className="font-mono" /></Field>
      <div><SubmitButton variant="secondary">Save filtering settings</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function CreateMailboxForm({ domainId, domain, defaultQuota, maxQuota }: { domainId: string; domain: string; defaultQuota: number; maxQuota: number }) {
  const [state, action] = useAction(createMailboxAction);
  const kept = (state.data ?? {}) as Record<string, string>;
  return (
    <form action={action} className="flex flex-col gap-3" data-testid="create-mailbox">
      <Hidden name="domain" value={domainId} />
      <div className="grid gap-3 sm:grid-cols-2">
        <TextField key={`lp-${kept.local_part ?? ""}`} label={`Address (before @${domain})`} name="local_part" placeholder="sales" defaultValue={kept.local_part ?? ""} required state={state} autoComplete="off" spellCheck={false} />
        <TextField key={`nm-${kept.name ?? ""}`} label="Display name" name="name" placeholder="Sales team" defaultValue={kept.name ?? ""} state={state} />
        <TextField key={`q-${kept.quota_mb ?? ""}`} label="Storage (MB)" name="quota_mb" type="number" min={1} max={maxQuota} defaultValue={kept.quota_mb || defaultQuota} hint={`Up to ${maxQuota} MB on your plan.`} state={state} />
      </div>
      <PasswordField label="Password" name="password" state={state} autoComplete="new-password" hint="You choose it; we never generate, show or email it. Use at least 12 characters." />
      <CheckField name="force_password_change" label="Ask for a new password at first sign-in" />
      <div><SubmitButton>Create mailbox</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function DeleteDomainForm({ domainId, domain }: { domainId: string; domain: string }) {
  const [state, action] = useAction(deleteDomainAction);
  return (
    <form action={action} className="flex flex-col gap-2" onSubmit={(e) => { if (!window.confirm(`Remove ${domain} from business email? All its mailboxes and mail are deleted. This cannot be undone.`)) e.preventDefault(); }}>
      <Hidden name="domain" value={domainId} />
      <p className="type-body-sm text-ink-muted">Removes the domain and every mailbox on it, with all their mail. Mailboxes must be empty of pending work first.</p>
      <div><SubmitButton variant="danger">Remove domain</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function PasswordForm({ mailboxId }: { mailboxId: string }) {
  const [state, action] = useAction(passwordAction);
  return (
    <form action={action} className="flex flex-col gap-3" data-testid="change-password">
      <Hidden name="mailbox" value={mailboxId} />
      <PasswordField label="New password" name="password" state={state} autoComplete="new-password" hint="At least 12 characters. Not shown again, not stored by us in readable form." />
      <PasswordField label="Repeat the new password" name="confirm" state={state} autoComplete="new-password" />
      <CheckField name="force_password_change" label="Ask the user to change it at next sign-in" />
      <div><SubmitButton variant="secondary">Change password</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function QuotaForm({ mailboxId, quota, max, used }: { mailboxId: string; quota: number; max: number; used: number | null }) {
  const [state, action] = useAction(quotaAction);
  return (
    <form action={action} className="flex flex-col gap-3">
      <Hidden name="mailbox" value={mailboxId} />
      <TextField label="Storage (MB)" name="quota_mb" type="number" min={Math.max(1, used ?? 1)} max={max} defaultValue={quota} hint={`Between ${Math.max(1, used ?? 1)} and ${max} MB. Taken from your plan’s shared pool.`} state={state} />
      <div><SubmitButton variant="secondary">Change storage</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function SuspendForm({ mailboxId, suspended }: { mailboxId: string; suspended: boolean }) {
  const [state, action] = useAction(suspendAction);
  return (
    <form action={action} className="flex flex-col gap-2" onSubmit={(e) => { if (!suspended && !window.confirm("Suspend this mailbox? Sign-in and sending stop; mail is kept.")) e.preventDefault(); }}>
      <Hidden name="mailbox" value={mailboxId} />
      <Hidden name="on" value={suspended ? "0" : "1"} />
      <p className="type-body-sm text-ink-muted">{suspended ? "Suspended: the user cannot sign in or send. Mail already stored is kept." : "Suspending blocks sign-in and sending but keeps all mail. You can reactivate it at any time."}</p>
      <div><SubmitButton variant="secondary">{suspended ? "Reactivate mailbox" : "Suspend mailbox"}</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function DeleteMailboxForm({ mailboxId, domainId, address }: { mailboxId: string; domainId: string; address: string }) {
  const [state, action] = useAction(deleteMailboxAction);
  return (
    <form action={action} className="flex flex-col gap-3" data-testid="delete-mailbox">
      <Hidden name="mailbox" value={mailboxId} />
      <Hidden name="domain" value={domainId} />
      <p className="type-body-md text-ink-muted">Deleting removes the mailbox and <strong className="text-ink">all its mail, permanently</strong>. Type <span className="type-mono-sm text-ink">{address}</span> to confirm.</p>
      <TextField label="Mailbox address" name="confirm" required state={state} autoComplete="off" spellCheck={false} />
      <div><SubmitButton variant="danger">Delete mailbox permanently</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function MigrationForm({ mailboxId }: { mailboxId: string }) {
  const [state, action] = useAction(migrationAction);
  return (
    <form action={action} className="flex flex-col gap-3" data-testid="start-migration">
      <Hidden name="mailbox" value={mailboxId} />
      <p className="type-body-sm text-ink-muted">Copies mail from an IMAP account at your old provider into this mailbox, then keeps syncing until you remove the migration. The old password is used to set it up and is not shown again.</p>
      <div className="grid gap-3 sm:grid-cols-2">
        <TextField label="Old IMAP server" name="host" placeholder="imap.oldprovider.com" required state={state} autoComplete="off" spellCheck={false} />
        <Field label="Port and security"><Select name="port" defaultValue="993"><option value="993">993 (SSL/TLS)</option><option value="143">143 (STARTTLS)</option></Select></Field>
        <TextField label="Old username" name="user" required state={state} autoComplete="off" />
        <TextField label="Sync every (minutes)" name="interval_minutes" type="number" min={5} max={1440} defaultValue={20} state={state} />
      </div>
      <PasswordField label="Old password" name="password" state={state} autoComplete="off" />
      <CheckField name="delete_from_source" label="Delete mail from the old server after copying" description="Off by default. Leave it off until you have checked the copy." />
      <div><SubmitButton variant="secondary">Start migration</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function RemoveMigrationForm({ mailboxId, migrationId }: { mailboxId: string; migrationId: string }) {
  const [state, action] = useAction(removeMigrationAction);
  return (
    <form action={action} className="flex flex-col gap-1" onSubmit={(e) => { if (!window.confirm("Stop and remove this migration? Mail already copied stays in the mailbox.")) e.preventDefault(); }}>
      <Hidden name="mailbox" value={mailboxId} />
      <Hidden name="migration" value={migrationId} />
      <div><SubmitButton variant="ghost" size="sm">Remove</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}
