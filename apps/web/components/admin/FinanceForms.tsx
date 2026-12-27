"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button, Field, Input, Select, Textarea } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import type { FormState } from "@/lib/auth/form";
import { staffBilling } from "@/lib/billing/actions";

/* Finance console forms that don't fit the schema-driven EntityForm: a multi-line invoice, the
   statement import and the export picker. Money is typed as decimals; the API validates again. */

function Result({ state }: { state: FormState }) {
  if (state.status === "idle") return null;
  const extra = state.status === "error" && state.fieldErrors ? Object.entries(state.fieldErrors).map(([k, v]) => `${k}: ${v}`).join(" ") : "";
  return <Notice tone={state.status === "ok" ? "success" : "danger"}>{state.message} {extra}</Notice>;
}

type Line = { description: string; quantity: string; unit_amount: string; tax_class: string; revenue_account: string };
const EMPTY: Line = { description: "", quantity: "1", unit_amount: "", tax_class: "standard", revenue_account: "4300" };
const ACCOUNTS = [["4000", "Hosting & servers"], ["4100", "Domains"], ["4200", "Email & add-ons"], ["4300", "Services & other"]];

export function InvoiceCreator({ organizations, preselected, search, currencies }: { organizations: { id: string; name: string }[]; preselected?: string; search: string; currencies: string[] }) {
  const router = useRouter();
  const [org, setOrg] = React.useState(preselected ?? organizations[0]?.id ?? "");
  const [currency, setCurrency] = React.useState(currencies[0] ?? "BDT");
  const [lines, setLines] = React.useState<Line[]>([{ ...EMPTY }]);
  const [due, setDue] = React.useState("7");
  const [notes, setNotes] = React.useState("");
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const [key, setKey] = React.useState(() => crypto.randomUUID().replace(/-/g, ""));
  const set = (i: number, patch: Partial<Line>) => setLines((ls) => ls.map((l, k) => (k === i ? { ...l, ...patch } : l)));
  const subtotal = lines.reduce((s, l) => s + (Number(l.quantity) || 0) * (Number(l.unit_amount) || 0), 0);

  const submit = (draft: boolean) => start(async () => {
    const r = await staffBilling("invoices", "POST", { organization_id: org, currency, due_days: Number(due), notes: notes || null, draft, lines: lines.map((l) => ({ ...l, quantity: Number(l.quantity), unit_amount: l.unit_amount })) }, key);
    setState(r);
    if (r.status === "ok" && typeof r.data?.id === "string") { setKey(crypto.randomUUID().replace(/-/g, "")); router.push(`/admin/billing/invoices/${r.data.id}`); }
  });

  return (
    <div className="flex flex-col gap-4">
      <form action="/admin/billing/invoices/new" className="flex flex-wrap items-end gap-2">
        <Field label="Find a customer"><Input name="q" defaultValue={search} placeholder="Name, tax id or owner email" /></Field>
        <Button type="submit" variant="secondary" size="sm">Search</Button>
      </form>
      <form onSubmit={(e) => { e.preventDefault(); submit(false); }} className="flex flex-col gap-4" data-testid="invoice-creator">
        <div className="grid gap-3 sm:grid-cols-3">
          <Field label="Customer"><Select value={org} onChange={(e) => setOrg(e.target.value)} required>{organizations.length ? organizations.map((o) => <option key={o.id} value={o.id}>{o.name}</option>) : <option value="">No match — search above</option>}</Select></Field>
          <Field label="Currency"><Select value={currency} onChange={(e) => setCurrency(e.target.value)}>{currencies.map((c) => <option key={c}>{c}</option>)}</Select></Field>
          <Field label="Due in (days)"><Input type="number" min={0} max={120} value={due} onChange={(e) => setDue(e.target.value)} /></Field>
        </div>
        <fieldset className="flex flex-col gap-3">
          <legend className="type-label mb-1 text-ink">Lines</legend>
          {lines.map((l, i) => (
            <div key={i} className="grid gap-2 rounded-lg border border-line p-3 sm:grid-cols-12">
              <Field label="Description" className="sm:col-span-5"><Input value={l.description} onChange={(e) => set(i, { description: e.target.value })} required maxLength={250} /></Field>
              <Field label="Qty" className="sm:col-span-1"><Input inputMode="decimal" value={l.quantity} onChange={(e) => set(i, { quantity: e.target.value })} required /></Field>
              <Field label={`Unit price (${currency})`} hint="Before tax" className="sm:col-span-2"><Input inputMode="decimal" value={l.unit_amount} onChange={(e) => set(i, { unit_amount: e.target.value })} required placeholder="0.00" /></Field>
              <Field label="Tax class" className="sm:col-span-2"><Input value={l.tax_class} onChange={(e) => set(i, { tax_class: e.target.value })} /></Field>
              <Field label="Revenue account" className="sm:col-span-2"><Select value={l.revenue_account} onChange={(e) => set(i, { revenue_account: e.target.value })}>{ACCOUNTS.map(([v, n]) => <option key={v} value={v}>{v} {n}</option>)}</Select></Field>
              {lines.length > 1 ? <Button type="button" variant="ghost" size="sm" className="justify-self-start text-danger sm:col-span-12" onClick={() => setLines((ls) => ls.filter((_, k) => k !== i))}>Remove line</Button> : null}
            </div>
          ))}
          <Button type="button" variant="ghost" size="sm" className="self-start" onClick={() => setLines((ls) => [...ls, { ...EMPTY }])} disabled={lines.length >= 50}>Add line</Button>
        </fieldset>
        <Field label="Notes on the invoice"><Textarea value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={2000} rows={2} /></Field>
        <p className="type-body-sm text-ink-muted">Subtotal before tax: <span className="tabular-nums text-ink">{currency} {subtotal.toFixed(2)}</span></p>
        <Result state={state} />
        <div className="flex flex-wrap gap-2">
          <Button type="submit" loading={pending} disabled={!org}>Issue and email</Button>
          <Button type="button" variant="secondary" loading={pending} disabled={!org} onClick={() => submit(true)}>Save as draft</Button>
        </div>
      </form>
    </div>
  );
}

export function StatementImport({ gateways }: { gateways: { code: string; name: string }[] }) {
  const router = useRouter();
  const today = new Date().toISOString().slice(0, 10);
  const [state, setState] = React.useState<FormState>({ status: "idle" });
  const [pending, start] = React.useTransition();
  const [csv, setCsv] = React.useState("");
  return (
    <form className="flex flex-col gap-3" onSubmit={(e) => {
      e.preventDefault();
      const f = new FormData(e.currentTarget);
      start(async () => {
        const r = await staffBilling("reconciliation/statements", "POST", { gateway: f.get("gateway"), from: f.get("from"), to: f.get("to"), csv });
        setState(r);
        if (r.status === "ok" && typeof r.data?.id === "string") router.push(`/admin/billing/reconciliation?run=${r.data.id}`);
      });
    }}>
      <div className="grid gap-3 sm:grid-cols-3">
        <Field label="Gateway"><Select name="gateway">{gateways.map((g) => <option key={g.code} value={g.code}>{g.name}</option>)}</Select></Field>
        <Field label="From"><Input type="date" name="from" defaultValue={today} required /></Field>
        <Field label="To"><Input type="date" name="to" defaultValue={today} required /></Field>
      </div>
      <Field label="Settlement statement (CSV)" hint="Columns: transaction id, amount, currency. A header row is fine. Paste it or choose a file.">
        <Textarea value={csv} onChange={(e) => setCsv(e.target.value)} rows={6} className="font-mono" required />
      </Field>
      <input type="file" accept=".csv,text/csv" aria-label="Choose a CSV file" className="type-body-sm" onChange={async (e) => { const file = e.target.files?.[0]; if (file) setCsv(await file.text()); }} />
      <Result state={state} />
      <Button type="submit" loading={pending} className="self-start">Reconcile</Button>
    </form>
  );
}

export function ExportPicker() {
  const now = new Date();
  const first = new Date(now.getFullYear(), now.getMonth() - 1, 1).toISOString().slice(0, 10);
  const last = new Date(now.getFullYear(), now.getMonth(), 0).toISOString().slice(0, 10);
  return (
    <form action="/admin/billing-export" method="get" className="flex flex-wrap items-end gap-3">
      <Field label="Report">
        <Select name="report" defaultValue="journal">
          <option value="journal">General journal (every ledger line)</option>
          <option value="trial_balance">Trial balance at the end date</option>
          <option value="invoices">Invoices issued</option>
          <option value="credit_notes">Credit notes</option>
          <option value="payments">Payments received</option>
          <option value="tax">Tax collected by rate</option>
        </Select>
      </Field>
      <Field label="From"><Input type="date" name="from" defaultValue={first} required /></Field>
      <Field label="To"><Input type="date" name="to" defaultValue={last} required /></Field>
      <Button type="submit">Download CSV</Button>
    </form>
  );
}
