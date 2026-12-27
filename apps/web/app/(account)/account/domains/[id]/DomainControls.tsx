"use client";
import * as React from "react";
import { Field, Textarea } from "@nelsis/ui";
import { FormAlert, SubmitButton, TextField, useAction } from "@/components/auth/FormBits";
import { AddDomainButton } from "@/components/site/AddDomainButton";
import { cancelTransferAction, contactAction, nameserversAction, toggleAction, transferOutAction } from "@/lib/domains/actions";
import type { DomainContacts } from "@/lib/portal/types";

/* Controls for a domain at its registrar. Each one sends a request; the page shows the new value after the registrar has confirmed it. */

export function NameserversForm({ domainId, current }: { domainId: string; current: string[] }) {
  const [state, action] = useAction(nameserversAction);
  return (
    <form action={action} className="flex flex-col gap-3">
      <input type="hidden" name="domain" value={domainId} />
      <Field label="Name servers" hint="One per line, at least two. Changing them moves DNS hosting away from NELSIS unless they are ours." error={state.fieldErrors?.nameservers}>
        <Textarea name="nameservers" rows={4} defaultValue={current.join("\n")} spellCheck={false} className="font-mono" required />
      </Field>
      <div><SubmitButton variant="secondary">Update name servers</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function ToggleForm({ domainId, kind, on, title, description, onLabel, offLabel, pending }: {
  domainId: string; kind: "lock" | "privacy" | "dnssec"; on: boolean; title: string; description: string; onLabel: string; offLabel: string; pending?: boolean;
}) {
  const [state, action] = useAction(toggleAction);
  return (
    <form action={action} className="flex flex-col gap-2">
      <input type="hidden" name="domain" value={domainId} />
      <input type="hidden" name="kind" value={kind} />
      <input type="hidden" name="on" value={on ? "0" : "1"} />
      <p className="type-body-md text-ink-muted"><strong className="text-ink">{title}: {on ? onLabel : offLabel}.</strong> {description}</p>
      {pending ? <p className="type-body-sm text-warning">A change is being applied at the registrar.</p> : null}
      <div><SubmitButton variant="secondary" disabled={pending}>{on ? `Turn ${title.toLowerCase()} off` : `Turn ${title.toLowerCase()} on`}</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function TransferOutForm({ domainId, blocked, authorized }: { domainId: string; blocked: string | null; authorized: string | null }) {
  const [state, action] = useAction(transferOutAction);
  return (
    <form action={action} className="flex flex-col gap-3">
      <input type="hidden" name="domain" value={domainId} />
      <p className="type-body-md text-ink-muted">Moving this domain to another registrar? We ask the registrar to unlock it and send the authorization code to the domain contact’s email. The code is never shown here. Check the contact email first.</p>
      {authorized ? <p className="type-body-sm text-ink-muted">Last requested {authorized}.</p> : null}
      {blocked ? <p className="type-body-sm text-warning" role="status">{blocked}</p> : null}
      <div><SubmitButton variant="secondary" disabled={Boolean(blocked)}>Email me the transfer code</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function CancelTransferForm({ domainId }: { domainId: string }) {
  const [state, action] = useAction(cancelTransferAction);
  return (
    <form action={action} className="flex flex-col gap-2" onSubmit={(e) => { if (!window.confirm("Cancel this transfer?")) e.preventDefault(); }}>
      <input type="hidden" name="domain" value={domainId} />
      <div><SubmitButton variant="danger" size="sm">Cancel transfer</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

export function ContactForm({ domainId, data }: { domainId: string; data: DomainContacts }) {
  const [state, action] = useAction(contactAction);
  const c = data.contacts.find((x) => x.role === "registrant");
  const [first, ...rest] = (c?.name ?? "").split(" ");
  return (
    <form action={action} className="flex flex-col gap-3">
      <input type="hidden" name="domain" value={domainId} />
      <p className="type-body-sm text-ink-muted">A change of registrant is applied at the registrar by our domains team. Until then the details above stay as they are. Registries may block transfers away for 60 days after a change.</p>
      {data.pending_change ? <p className="type-body-sm text-warning" role="status">A change is already waiting for our team.</p> : null}
      <div className="grid gap-3 sm:grid-cols-2">
        <TextField label="First name" name="first_name" defaultValue={first ?? ""} required state={state} />
        <TextField label="Last name" name="last_name" defaultValue={rest.join(" ")} required state={state} />
        <TextField label="Organisation" name="organization" defaultValue={c?.organization ?? ""} state={state} />
        <TextField label="Email" name="email" type="email" defaultValue={c?.email ?? ""} required state={state} />
        <TextField label="Phone" name="phone" defaultValue={c?.phone ?? ""} hint="With country code, e.g. +8801711000000" required state={state} />
        <TextField label="Address" name="line1" defaultValue={c?.line1 ?? ""} required state={state} />
        <TextField label="City" name="city" defaultValue={c?.city ?? ""} required state={state} />
        <TextField label="State / region" name="region" defaultValue={c?.region ?? ""} state={state} />
        <TextField label="Postal code" name="postal_code" defaultValue={c?.postal_code ?? ""} required state={state} />
        <TextField label="Country (2-letter code)" name="country_code" defaultValue={c?.country_code ?? ""} maxLength={2} required state={state} />
      </div>
      <div><SubmitButton variant="secondary" disabled={data.pending_change}>Request change</SubmitButton></div>
      <FormAlert state={state} />
    </form>
  );
}

/** Adds a renewal to the cart. Renewal completes after payment, once the registrar shows the new expiry date. */
export function RenewControl({ fqdn, maxYears }: { fqdn: string; maxYears: number }) {
  const [years, setYears] = React.useState(1);
  const options = Array.from({ length: Math.min(maxYears, 10) }, (_, i) => i + 1);
  if (options.length === 0) return <p className="type-body-md text-ink-muted">This domain is already registered for the maximum term (10 years).</p>;
  return (
    <div className="flex flex-wrap items-end gap-3">
      <Field label="Renew for" className="w-40">
        <select value={years} onChange={(e) => setYears(Number(e.target.value))} className="type-body-md h-10 w-full rounded-md border border-line bg-surface px-3">
          {options.map((y) => <option key={y} value={y}>{y} {y === 1 ? "year" : "years"}</option>)}
        </select>
      </Field>
      <AddDomainButton domain={fqdn} kind="domain_renew" years={years} label="Add renewal to cart" />
    </div>
  );
}
