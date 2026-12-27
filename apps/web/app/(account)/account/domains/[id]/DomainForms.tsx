"use client";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { domainAutoRenewAction } from "../../portal-actions";

export function AutoRenewForm({ domainId, on }: { domainId: string; on: boolean }) {
  const [state, action] = useAction(domainAutoRenewAction);
  return (
    <form action={action} className="flex flex-col gap-3">
      <input type="hidden" name="domain" value={domainId} />
      <input type="hidden" name="auto_renew" value={on ? "0" : "1"} />
      <p className="type-body-md text-ink-muted">Auto-renew is <strong className="text-ink">{on ? "on" : "off"}</strong>. {on ? "We renew the domain before it expires and invoice the renewal." : "The domain expires unless you renew it."}</p>
      <div><SubmitButton variant={on ? "secondary" : "primary"}>{on ? "Turn off auto-renew" : "Turn on auto-renew"}</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}
