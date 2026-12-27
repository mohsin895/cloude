"use client";
import * as React from "react";
import { Button, Field, Modal, Textarea } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { cancelServiceAction, powerAction } from "../../portal-actions";

const OPS = [
  { op: "start", label: "Start", when: (p: string | null) => p !== "running", confirm: null },
  { op: "reboot", label: "Reboot", when: (p: string | null) => p !== "stopped", confirm: "Reboot this server? Running processes stop and unsaved data in memory is lost." },
  { op: "stop", label: "Stop", when: (p: string | null) => p !== "stopped", confirm: "Stop this server? Websites and applications on it go offline until you start it again." },
] as const;

export function PowerControls({ serviceId, powerState, disabled }: { serviceId: string; powerState: string | null; disabled: boolean }) {
  const [state, action] = useAction(powerAction);
  const [confirm, setConfirm] = React.useState<(typeof OPS)[number] | null>(null);
  const formRef = React.useRef<HTMLFormElement>(null);
  const opRef = React.useRef<HTMLInputElement>(null);
  const run = (o: (typeof OPS)[number]) => {
    if (opRef.current) opRef.current.value = o.op;
    formRef.current?.requestSubmit();
    setConfirm(null);
  };
  return (
    <form ref={formRef} action={action} className="flex flex-col gap-3">
      <input type="hidden" name="service" value={serviceId} />
      <input ref={opRef} type="hidden" name="operation" defaultValue="" />
      <div className="flex flex-wrap gap-2">
        {OPS.filter((o) => o.when(powerState)).map((o) => (
          <Button key={o.op} type="button" variant={o.op === "stop" ? "secondary" : o.op === "start" ? "primary" : "secondary"} disabled={disabled} onClick={() => (o.confirm ? setConfirm(o) : run(o))}>{o.label}</Button>
        ))}
      </div>
      <FormAlert state={state} />
      <Modal open={confirm !== null} onOpenChange={(v) => !v && setConfirm(null)} title={`${confirm?.label ?? ""} server`} description={confirm?.confirm ?? undefined}
        footer={<><Button variant="ghost" onClick={() => setConfirm(null)}>Keep running</Button><Button variant={confirm?.op === "stop" ? "danger" : "primary"} onClick={() => confirm && run(confirm)}>{confirm?.label}</Button></>}>
        <p className="type-body-md text-ink-muted">The request is queued and carried out by the infrastructure team or the provider integration. You can follow it under Recent operations.</p>
      </Modal>
    </form>
  );
}

export function CancelService({ serviceId, pending, periodEnd }: { serviceId: string; pending: boolean; periodEnd: string }) {
  const [state, action] = useAction(cancelServiceAction);
  const [open, setOpen] = React.useState(false);
  React.useEffect(() => { if (state.status === "ok") setOpen(false); }, [state]);
  if (pending) {
    return (
      <form action={action} className="flex flex-col gap-3">
        <input type="hidden" name="service" value={serviceId} /><input type="hidden" name="withdraw" value="1" />
        <p className="type-body-md text-ink">This service is set to end on {periodEnd}. Nothing more will be billed for it.</p>
        <div><SubmitButton variant="secondary">Keep this service</SubmitButton></div>
        <FormAlert state={state} />
      </form>
    );
  }
  return (
    <div className="flex flex-col gap-3">
      <p className="type-body-md text-ink-muted">Cancelling stops renewal. The service keeps running until the end of the period you have paid for ({periodEnd}); data is removed after that.</p>
      <div><Button variant="secondary" className="text-danger" onClick={() => setOpen(true)}>Cancel service…</Button></div>
      <FormAlert state={state} />
      <Modal open={open} onOpenChange={setOpen} title="Cancel this service?" description={`It keeps running until ${periodEnd}. Back up anything you need before then.`}>
        <form action={action} className="flex flex-col gap-4">
          <input type="hidden" name="service" value={serviceId} />
          <Field label="Reason for cancelling" hint="Kept with the cancellation record, and it helps us improve." error={state.fieldErrors?.reason} required><Textarea name="reason" rows={3} required minLength={3} maxLength={500} /></Field>
          <div className="flex justify-end gap-2"><Button type="button" variant="ghost" onClick={() => setOpen(false)}>Keep service</Button><SubmitButton variant="danger">Cancel at period end</SubmitButton></div>
        </form>
      </Modal>
    </div>
  );
}
