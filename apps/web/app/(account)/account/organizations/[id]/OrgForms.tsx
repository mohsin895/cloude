"use client";
import * as React from "react";
import { Badge, Button, Checkbox, Field, Select } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { CodeField, FormAlert, PasswordField, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import { formatDate, ROLE_LABEL } from "@/lib/auth/format";
import type { OrgDetail, OrgInvitation, OrgMember, OrgRole } from "@/lib/auth/types";
import { createApiTokenAction, invitationAction, inviteMemberAction, leaveOrganizationAction, memberAction, transferOwnershipAction, updateOrganizationAction } from "../../actions";

const ASSIGNABLE: OrgRole[] = ["admin", "billing", "technical"];

export function OrgDetailsForm({ org }: { org: OrgDetail }) {
  const [state, action] = useAction(updateOrganizationAction);
  return (
    <form action={action} className="grid gap-4 sm:grid-cols-2">
      <div className="sm:col-span-2"><FormAlert state={state} /></div>
      <input type="hidden" name="org" value={org.id} />
      <TextField label="Name" name="name" defaultValue={org.name} required state={state} />
      <TextField label="Legal name" name="legal_name" defaultValue={org.legal_name ?? ""} state={state} hint="As it should appear on invoices." />
      <TextField label="Tax ID (BIN/VAT)" name="tax_id" defaultValue={org.tax_id ?? ""} state={state} />
      <div className="sm:col-span-2"><SubmitButton>Save details</SubmitButton></div>
    </form>
  );
}

export function MembersTable({ orgId, members, myRole }: { orgId: string; members: OrgMember[]; myRole: OrgRole }) {
  const [state, action] = useAction(memberAction);
  return (
    <div className="flex flex-col gap-3">
      <FormAlert state={state} />
      <ul className="divide-y divide-line" data-testid="members">
        {members.map((m) => (
          <li key={m.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
            <div className="min-w-0">
              <p className="type-label text-ink">{m.name}{m.you ? <span className="text-ink-muted"> (you)</span> : null}</p>
              <p className="type-body-sm text-ink-muted">{m.email} · joined {formatDate(m.joined_at)}{!m.mfa_enabled ? " · no two-factor" : ""}</p>
            </div>
            {m.can_manage ? (
              <form action={action} className="flex items-center gap-2">
                <input type="hidden" name="org" value={orgId} />
                <input type="hidden" name="member" value={m.id} />
                <label className="sr-only" htmlFor={`role-${m.id}`}>Role for {m.name}</label>
                <Select id={`role-${m.id}`} name="role" defaultValue={m.role} size="sm">
                  {ASSIGNABLE.filter((r) => myRole === "owner" || r !== "admin").map((r) => <option key={r} value={r}>{ROLE_LABEL[r]}</option>)}
                </Select>
                <Button type="submit" name="op" value="role" size="sm" variant="secondary">Change role</Button>
                <Button type="submit" name="op" value="remove" size="sm" variant="ghost" className="text-danger">Remove</Button>
              </form>
            ) : <Badge tone={m.role === "owner" ? "primary" : "neutral"}>{ROLE_LABEL[m.role]}</Badge>}
          </li>
        ))}
      </ul>
    </div>
  );
}

export function InviteForm({ orgId, myRole }: { orgId: string; myRole: OrgRole }) {
  const [state, action] = useAction(inviteMemberAction);
  const ref = React.useRef<HTMLFormElement>(null);
  React.useEffect(() => { if (state.status === "ok") ref.current?.reset(); }, [state]);
  return (
    <form ref={ref} action={action} className="grid gap-4 sm:grid-cols-[1fr_180px_auto] sm:items-end">
      <div className="sm:col-span-3"><FormAlert state={state} /></div>
      <input type="hidden" name="org" value={orgId} />
      <TextField label="Email address" name="email" type="email" required state={state} />
      <Field label="Role" error={state.fieldErrors?.role}>
        <Select name="role" defaultValue="technical">{ASSIGNABLE.filter((r) => myRole === "owner" || r !== "admin").map((r) => <option key={r} value={r}>{ROLE_LABEL[r]}</option>)}</Select>
      </Field>
      <SubmitButton>Send invitation</SubmitButton>
    </form>
  );
}

export function InvitationsList({ orgId, invitations }: { orgId: string; invitations: OrgInvitation[] }) {
  const [state, action] = useAction(invitationAction);
  if (invitations.length === 0) return <p className="type-body-sm text-ink-muted">No pending invitations.</p>;
  return (
    <div className="flex flex-col gap-3">
      <FormAlert state={state} />
      <ul className="divide-y divide-line" data-testid="invitations">
        {invitations.map((i) => (
          <li key={i.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
            <div>
              <p className="type-label text-ink">{i.email} <Badge className="ml-1">{ROLE_LABEL[i.role]}</Badge>{i.expired ? <Badge tone="warning" className="ml-1">Expired</Badge> : null}</p>
              <p className="type-body-sm text-ink-muted">{i.expired ? "Expired" : "Expires"} {formatDate(i.expires_at)} · sent {i.send_count}×</p>
            </div>
            <form action={action} className="flex gap-1">
              <input type="hidden" name="org" value={orgId} />
              <input type="hidden" name="invitation" value={i.id} />
              <Button type="submit" name="op" value="resend" size="sm" variant="ghost">Resend</Button>
              <Button type="submit" name="op" value="revoke" size="sm" variant="ghost" className="text-danger">Withdraw</Button>
            </form>
          </li>
        ))}
      </ul>
    </div>
  );
}

export function ApiTokenForm({ orgId, grantable, labels }: { orgId: string; grantable: string[]; labels: Record<string, string> }) {
  const [state, action] = useAction(createApiTokenAction);
  const token = state.data?.token as string | undefined;
  return (
    <form action={action} className="flex flex-col gap-4">
      <FormAlert state={state} />
      {token ? (
        <div className="rounded-lg border border-warning/30 bg-warning-soft p-4">
          <p className="type-label text-ink">Your new token</p>
          <code className="type-mono-sm mt-2 block break-all text-ink" data-testid="api-token">{token}</code>
          <Button size="sm" variant="secondary" className="mt-3" onClick={() => navigator.clipboard.writeText(token)}>Copy</Button>
        </div>
      ) : null}
      <input type="hidden" name="org" value={orgId} />
      <div className="grid gap-4 sm:grid-cols-[1fr_160px]">
        <TextField label="Token name" name="name" required maxLength={100} state={state} placeholder="e.g. Deployment pipeline" />
        <Field label="Expires after"><Select name="expires_in_days" defaultValue="90"><option value="7">7 days</option><option value="30">30 days</option><option value="90">90 days</option><option value="365">1 year</option></Select></Field>
      </div>
      <div className="grid gap-4 sm:grid-cols-3">
        <Field label="Environment" hint="Sandbox keys work only on the sample-data sandbox."><Select name="environment" defaultValue="live"><option value="live">Live</option><option value="sandbox">Sandbox</option></Select></Field>
        <TextField label="Requests per minute" name="rate_limit_per_minute" inputMode="numeric" state={state} hint="Leave empty for the default limit." />
        <TextField label="Allowed IP addresses" name="ip_allowlist" state={state} hint="Optional. Addresses or CIDR ranges, separated by spaces." />
      </div>
      <fieldset>
        <legend className="type-label mb-2 text-ink">Permissions</legend>
        <div className="grid gap-2 sm:grid-cols-2">
          {grantable.map((p) => <Checkbox key={p} name="scopes" value={p} label={labels[p] ?? p} description={p} />)}
        </div>
        {state.fieldErrors?.scopes ? <p className="type-body-sm mt-2 text-danger">{state.fieldErrors.scopes}</p> : null}
      </fieldset>
      <div><SubmitButton>Create token</SubmitButton></div>
    </form>
  );
}

export function TransferOwnership({ orgId, members, hasPassword }: { orgId: string; members: OrgMember[]; hasPassword: boolean }) {
  const [state, action] = useAction(transferOwnershipAction);
  const candidates = members.filter((m) => !m.you);
  if (candidates.length === 0) return <p className="type-body-sm text-ink-muted">Invite another member before you can transfer ownership.</p>;
  return (
    <form action={action} className="grid gap-4 sm:max-w-[420px]">
      <FormAlert state={state} />
      <input type="hidden" name="org" value={orgId} />
      <Field label="New owner"><Select name="member_id">{candidates.map((m) => <option key={m.id} value={m.id}>{m.name} ({m.email})</option>)}</Select></Field>
      {hasPassword ? <PasswordField label="Confirm with your password" name="password" state={state} /> : <CodeField label="Confirm with a two-factor code" state={state} autoFocus={false} />}
      <Notice tone="warning">You will become an administrator. Only the new owner can transfer ownership back.</Notice>
      <div><SubmitButton variant="danger">Transfer ownership</SubmitButton></div>
    </form>
  );
}

export function LeaveOrganization({ orgId }: { orgId: string }) {
  const [state, action] = useAction(leaveOrganizationAction);
  return (
    <form action={action} className="flex flex-col gap-3">
      <FormAlert state={state} />
      <input type="hidden" name="org" value={orgId} />
      <div><SubmitButton variant="danger">Leave organisation</SubmitButton></div>
    </form>
  );
}
