"use client";
import { Button, Checkbox } from "@nelsis/ui";
import { FormAlert, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import type { Permission, StaffRole } from "@/lib/auth/types";
import { deleteRoleAction, saveRoleAction } from "../../actions";

export function RoleForm({ role, permissions }: { role?: StaffRole; permissions: Permission[] }) {
  const [state, action] = useAction(saveRoleAction);
  const [del, delAction] = useAction(deleteRoleAction);
  const locked = role?.slug === "super-admin";
  const modules = [...new Set(permissions.map((p) => p.module))];
  const has = new Set(role?.permissions ?? []);
  return (
    <div className="flex flex-col gap-4 pt-3">
      <form action={action} className="flex flex-col gap-4">
        <FormAlert state={state} />
        {role ? <input type="hidden" name="id" value={role.id} /> : null}
        <div className="grid gap-4 sm:grid-cols-2">
          {!role ? <TextField label="Identifier" name="slug" required pattern="[a-z][a-z0-9-]*" hint="Lower-case letters, numbers and dashes." state={state} /> : null}
          <TextField label="Name" name="name" defaultValue={role?.name} required state={state} />
        </div>
        <fieldset disabled={locked}>
          <legend className="type-label mb-2 text-ink">Permissions {locked ? <span className="text-ink-muted">(the super administrator always has all)</span> : null}</legend>
          <div className="grid gap-4 sm:grid-cols-2">
            {modules.map((m) => (
              <div key={m} className="rounded-lg border border-line p-3">
                <p className="type-overline mb-2 text-ink-subtle">{m}</p>
                <div className="flex flex-col gap-2">{permissions.filter((p) => p.module === m).map((p) => <Checkbox key={p.id} name="permissions" value={p.name} label={p.description ?? p.name} description={p.name} defaultChecked={locked || has.has(p.name)} />)}</div>
              </div>
            ))}
          </div>
        </fieldset>
        {!locked ? <div><SubmitButton size="sm">{role ? "Save role" : "Create role"}</SubmitButton></div> : null}
      </form>
      {role && !role.is_system ? (
        <form action={delAction}><FormAlert state={del} /><input type="hidden" name="id" value={role.id} /><Button type="submit" size="sm" variant="ghost" className="text-danger">Delete role</Button></form>
      ) : null}
    </div>
  );
}
