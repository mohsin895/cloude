"use client";
import * as React from "react";
import { Button, Field, Input, Modal, Select } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import type { DnsRecord } from "@/lib/portal/types";
import { deleteDnsRecordAction, saveDnsRecordAction } from "../../portal-actions";

const TYPES = ["A", "AAAA", "CNAME", "MX", "TXT", "NS", "SRV", "CAA"];
const HINT: Record<string, string> = {
  A: "IPv4 address, e.g. 203.0.113.10", AAAA: "IPv6 address, e.g. 2001:db8::1", CNAME: "Target host name, e.g. app.example.net", MX: "Mail server host name",
  TXT: "Text value, e.g. an SPF or verification string", NS: "Name server host name", SRV: "weight port target, e.g. 5 5060 sip.example.com", CAA: 'flags tag "value", e.g. 0 issue "letsencrypt.org"',
};

export function RecordForm({ zone, zoneName, record, onDone }: { zone: string; zoneName: string; record?: DnsRecord; onDone?: () => void }) {
  const [state, action] = useAction(saveDnsRecordAction);
  const [type, setType] = React.useState(record?.type ?? "A");
  // Controlled fields: React resets uncontrolled forms after an action, which would wipe input on a validation error.
  const [v, setV] = React.useState({ name: record?.name ?? "", content: record?.content ?? "", ttl: String(record?.ttl ?? 3600), priority: String(record?.priority ?? 10) });
  const bind = (k: keyof typeof v) => ({ name: k, value: v[k], onChange: (e: React.ChangeEvent<HTMLInputElement>) => setV((o) => ({ ...o, [k]: e.target.value })) });
  React.useEffect(() => { if (state.status === "ok" && !record) setV((o) => ({ ...o, name: "", content: "" })); }, [state, record]);
  React.useEffect(() => { if (state.status === "ok") onDone?.(); }, [state, onDone]);
  const err = (k: string) => state.fieldErrors?.[k];
  return (
    <form action={action} className="flex flex-col gap-4" data-testid="dns-record-form">
      <input type="hidden" name="zone" value={zone} />
      {record ? <input type="hidden" name="record" value={record.id} /> : null}
      <div className="grid gap-4 sm:grid-cols-[8rem_1fr]">
        <Field label="Type" error={err("type")}><Select name="type" value={type} onChange={(e) => setType(e.target.value)}>{TYPES.map((t) => <option key={t}>{t}</option>)}</Select></Field>
        <Field label="Name" hint={`Use @ for ${zoneName} itself`} error={err("name")}><Input {...bind("name")} placeholder="@ or www" maxLength={253} /></Field>
      </div>
      <Field label="Value" hint={HINT[type]} error={err("content")} required><Input {...bind("content")} required maxLength={2048} /></Field>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="TTL (seconds)" error={err("ttl")}><Input {...bind("ttl")} type="number" min={60} max={604800} /></Field>
        {type === "MX" || type === "SRV" ? <Field label="Priority" error={err("priority")} required><Input {...bind("priority")} type="number" min={0} max={65535} required /></Field> : null}
      </div>
      <FormAlert state={state} />
      <div><SubmitButton>{record ? "Save record" : "Add record"}</SubmitButton></div>
    </form>
  );
}

export function RecordRowActions({ zone, zoneName, record }: { zone: string; zoneName: string; record: DnsRecord }) {
  const [edit, setEdit] = React.useState(false);
  const [del, setDel] = React.useState(false);
  const [state, action] = useAction(deleteDnsRecordAction);
  return (
    <div className="flex justify-end gap-1">
      <Button size="sm" variant="ghost" onClick={() => setEdit(true)} aria-label={`Edit ${record.type} record ${record.name}`}>Edit</Button>
      <Button size="sm" variant="ghost" className="text-danger" onClick={() => setDel(true)} aria-label={`Delete ${record.type} record ${record.name}`}>Delete</Button>
      <Modal open={edit} onOpenChange={setEdit} title={`Edit ${record.type} record`}><RecordForm zone={zone} zoneName={zoneName} record={record} onDone={() => setEdit(false)} /></Modal>
      <Modal open={del} onOpenChange={setDel} title="Delete this record?" description={`${record.type} ${record.name} → ${record.content}`}>
        <form action={action} className="flex flex-col gap-4">
          <input type="hidden" name="zone" value={zone} /><input type="hidden" name="record" value={record.id} />
          <p className="type-body-md text-ink-muted">Services that rely on this record may stop working once the change reaches resolvers.</p>
          <FormAlert state={state} />
          <div className="flex justify-end gap-2"><Button type="button" variant="ghost" onClick={() => setDel(false)}>Keep</Button><SubmitButton variant="danger">Delete record</SubmitButton></div>
        </form>
      </Modal>
    </div>
  );
}
