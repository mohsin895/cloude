"use client";
import * as React from "react";
import { Button, Input } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { renameDeviceAction } from "../actions";

export function DeviceRename({ id, label }: { id: string; label: string }) {
  const [open, setOpen] = React.useState(false);
  const [state, action] = useAction(renameDeviceAction);
  React.useEffect(() => { if (state.status === "ok") setOpen(false); }, [state]);
  if (!open) return <Button size="sm" variant="ghost" onClick={() => setOpen(true)}>Rename</Button>;
  return (
    <form action={action} className="flex items-center gap-2">
      <input type="hidden" name="id" value={id} />
      <label className="sr-only" htmlFor={`rename-${id}`}>Device name</label>
      <Input id={`rename-${id}`} name="label" defaultValue={label} maxLength={120} size="sm" autoFocus className="w-48" />
      <SubmitButton size="sm">Save</SubmitButton>
      <Button size="sm" variant="ghost" onClick={() => setOpen(false)}>Cancel</Button>
      <FormAlert state={state.status === "error" ? state : { status: "idle" }} />
    </form>
  );
}
