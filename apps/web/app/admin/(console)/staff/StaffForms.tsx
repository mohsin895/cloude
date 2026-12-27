"use client";
import { Button, Checkbox, Field, Select, Textarea } from "@nelsis/ui";
import { FormAlert, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import type { StaffRecord, StaffRole } from "@/lib/auth/types";
import { createStaffAction, staffUserOpAction, updateStaffAction } from "../../actions";

export function CreateStaffForm({ roles }: { roles: StaffRole[] }) {
  const [state, action] = useAction(createStaffAction);
  return (
    <form action={action} className="grid gap-4 sm:grid-cols-2">
      <div className="sm:col-span-2"><FormAlert state={state} /></div>
      <TextField label="Full name" name="name" required state={state} />
      <TextField label="Work email" name="email" type="email" required state={state} />
      <fieldset className="sm:col-span-2"><legend className="type-label mb-2 text-ink">Roles</legend>
        <div className="grid gap-2 sm:grid-cols-3">{roles.map((r) => <Checkbox key={r.id} name="role_ids" value={r.id} label={r.name} description={`${r.permissions.length} permissions`} />)}</div>
        {state.fieldErrors?.role_ids ? <p className="type-body-sm mt-1 text-danger">{state.fieldErrors.role_ids}</p> : null}
      </fieldset>
      <Field label="Allowed IP ranges (optional)" hint="One per line, e.g. 203.0.113.0/24. Leave empty for no extra restriction." className="sm:col-span-2" error={state.fieldErrors?.allowed_ips}>
        <Textarea name="allowed_ips" rows={2} />
      </Field>
      <div className="sm:col-span-2"><SubmitButton>Create account and send password link</SubmitButton></div>
    </form>
  );
}

export function EditStaffForm({ staff, roles, self }: { staff: StaffRecord; roles: StaffRole[]; self: boolean }) {
  const [state, action] = useAction(updateStaffAction);
  const [op, opAction] = useAction(staffUserOpAction);
  const mine = new Set(staff.roles.map((r) => r.id));
  return (
    <div className="flex flex-col gap-4 pt-3">
      <form action={action} className="grid gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2"><FormAlert state={state} /></div>
        <input type="hidden" name="id" value={staff.id} />
        <Field label="Status"><Select name="status" defaultValue={staff.status} disabled={self}><option value="active">Active</option><option value="suspended">Suspended</option></Select></Field>
        <Field label="Allowed IP ranges" hint="One per line. Empty = no extra restriction." error={state.fieldErrors?.allowed_ips}><Textarea name="allowed_ips" rows={2} defaultValue={staff.allowed_ips.join("\n")} disabled={self} /></Field>
        <fieldset className="sm:col-span-2" disabled={self}><legend className="type-label mb-2 text-ink">Roles</legend>
          <div className="grid gap-2 sm:grid-cols-3">{roles.map((r) => <Checkbox key={r.id} name="role_ids" value={r.id} label={r.name} defaultChecked={mine.has(r.id)} />)}</div>
        </fieldset>
        {self ? <p className="type-body-sm text-ink-muted sm:col-span-2">You can’t change your own status, roles or IP rules. Ask another administrator.</p> : <div className="sm:col-span-2"><SubmitButton size="sm">Save changes</SubmitButton></div>}
      </form>
      {!self ? (
        <form action={opAction} className="flex flex-wrap items-center gap-2 border-t border-line pt-4">
          <FormAlert state={op} />
          <input type="hidden" name="id" value={staff.id} />
          <Button type="submit" name="op" value="sessions" size="sm" variant="secondary">Sign out everywhere</Button>
          {staff.mfa_enabled ? <Button type="submit" name="op" value="reset-mfa" size="sm" variant="ghost" className="text-danger">Reset two-factor (lost device)</Button> : null}
        </form>
      ) : null}
    </div>
  );
}
