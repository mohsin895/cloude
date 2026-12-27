"use client";
import * as React from "react";
import Link from "next/link";
import { Field, Textarea } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { Status } from "@/components/portal/Bits";
import { formatDate } from "@/lib/auth/format";
import { bulkAction } from "@/lib/domains/actions";
import type { DomainRow } from "@/lib/portal/types";

/* The portfolio table with selection. A bulk action is sent to the registrar per domain; the result lists any domain that was skipped and why. */
export function DomainsBulk({ rows, canManage, base }: { rows: DomainRow[]; canManage: boolean; base: string }) {
  const [state, action] = useAction(bulkAction);
  const [picked, setPicked] = React.useState<Set<string>>(new Set());
  const [op, setOp] = React.useState("lock");
  const all = rows.length > 0 && picked.size === rows.length;
  const toggle = (id: string) => setPicked((p) => { const n = new Set(p); if (n.has(id)) n.delete(id); else n.add(id); return n; });
  return (
    <form action={action} className="flex flex-col gap-4">
      {canManage ? (
        <div className="flex flex-wrap items-end gap-3 rounded-lg border border-line bg-surface p-3">
          <Field label="Change selected domains" className="w-64">
            <select name="action" value={op} onChange={(e) => setOp(e.target.value)} className="type-body-md h-10 w-full rounded-md border border-line bg-surface px-3">
              <option value="lock">Lock</option><option value="unlock">Unlock</option><option value="privacy_on">WHOIS privacy on</option><option value="privacy_off">WHOIS privacy off</option>
              <option value="auto_renew_on">Auto-renew on</option><option value="auto_renew_off">Auto-renew off</option><option value="nameservers">Set name servers…</option>
            </select>
          </Field>
          {op === "nameservers" ? <Field label="Name servers (one per line)" className="w-72"><Textarea name="nameservers" rows={2} spellCheck={false} className="font-mono" /></Field> : null}
          <SubmitButton disabled={picked.size === 0}>Apply to {picked.size} selected</SubmitButton>
        </div>
      ) : null}
      <FormAlert state={state} />
      <div className="overflow-hidden rounded-lg border border-line bg-surface">
        <div className="overflow-x-auto">
          <table className="type-body-sm w-full border-collapse">
            <caption className="sr-only">Domains</caption>
            <thead className="bg-surface-sunken"><tr>
              {canManage ? <th scope="col" className="w-10 px-4 py-3"><input type="checkbox" aria-label="Select all domains" checked={all} onChange={() => setPicked(all ? new Set() : new Set(rows.map((r) => r.id)))} className="size-4" /></th> : null}
              {["Domain", "Status", "Expires", "Auto-renew", "Lock", "Privacy"].map((h) => <th key={h} scope="col" className="type-overline whitespace-nowrap border-b border-line px-4 py-3 text-left text-ink-muted">{h}</th>)}
            </tr></thead>
            <tbody className="divide-y divide-line [&_td]:px-4 [&_td]:py-3 [&_td]:align-top">
              {rows.map((d) => (
                <tr key={d.id}>
                  {canManage ? <td><input type="checkbox" name="domain_ids" value={d.id} checked={picked.has(d.id)} onChange={() => toggle(d.id)} aria-label={`Select ${d.fqdn}`} className="size-4" /></td> : null}
                  <td><Link href={`${base}/${d.id}`} className="type-label text-ink hover:underline">{d.fqdn}</Link></td>
                  <td><Status value={d.status} /></td>
                  <td className="whitespace-nowrap">{formatDate(d.expires_at)}{d.days_to_expiry !== null ? <span className={`type-body-sm block ${d.days_to_expiry < 30 ? "text-danger" : "text-ink-muted"}`}>{d.days_to_expiry < 0 ? `${-d.days_to_expiry} days ago` : `in ${d.days_to_expiry} days`}</span> : null}</td>
                  <td>{d.auto_renew ? "On" : <span className="text-warning">Off</span>}</td>
                  <td>{d.locked ? "Locked" : "Unlocked"}</td>
                  <td>{d.privacy ? "On" : "Off"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </form>
  );
}
