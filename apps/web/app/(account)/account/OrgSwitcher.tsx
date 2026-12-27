"use client";
import Link from "next/link";
import { switchOrganizationAction } from "./portal-actions";

/* Picks the organisation the portal shows. A plain form (works without JavaScript); with JavaScript it submits on change. */
export function OrgSwitcher({ current, organizations }: { current: string; organizations: { id: string; name: string; role: string }[] }) {
  return (
    <form action={switchOrganizationAction} className="flex w-full min-w-0 flex-col gap-1">
      <label htmlFor="org-switch" className="type-overline text-ink-subtle">Organisation</label>
      <div className="flex gap-1">
        <select id="org-switch" name="organization" defaultValue={current} onChange={(e) => e.currentTarget.form?.requestSubmit()}
          className="type-label h-9 min-w-0 flex-1 rounded-md border border-line bg-surface px-2 text-ink">
          {organizations.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
        </select>
        <noscript><button type="submit" className="type-label h-9 rounded-md border border-line px-2">Go</button></noscript>
      </div>
      <Link href="/account/organizations" className="type-body-sm text-ink-muted hover:text-ink">Manage organisations</Link>
    </form>
  );
}
