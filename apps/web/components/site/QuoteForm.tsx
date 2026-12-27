"use client";
import * as React from "react";
import { Field, Input, Select } from "@nelsis/ui";
import type { Location } from "@/lib/api/types";
import { ContactForm } from "./ContactForm";

/* Custom server quote request. The configuration is serialised into a structured block that
   is prepended to the message, so sales receives it in one readable ticket. */
export function QuoteForm({ locations }: { locations: Location[] }) {
  const [cfg, setCfg] = React.useState({ cpu: "", ram: "", storage: "", gpu: "None", location: "", term: "12 months", quantity: "1" });
  const set = (k: keyof typeof cfg) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setCfg((c) => ({ ...c, [k]: e.target.value }));
  const spec = [
    "Custom server request",
    `CPU: ${cfg.cpu || "not specified"}`, `Memory: ${cfg.ram || "not specified"}`, `Storage: ${cfg.storage || "not specified"}`,
    `GPU: ${cfg.gpu}`, `Location: ${cfg.location || "no preference"}`, `Term: ${cfg.term}`, `Quantity: ${cfg.quantity}`,
  ].join("\n");
  return (
    <ContactForm
      defaultTopic="sales"
      submitLabel="Request quote"
      messageLabel="Workload and anything else we should know"
      spec={
        <fieldset className="grid gap-5 rounded-lg border border-line bg-surface-sunken p-5 sm:grid-cols-2">
          <legend className="type-label px-1 text-ink">Configuration</legend>
          <input type="hidden" name="spec" value={spec} />
          <Field label="CPU" hint="Cores, family or a model"><Input value={cfg.cpu} onChange={set("cpu")} placeholder="e.g. 16 cores, high clock" /></Field>
          <Field label="Memory"><Input value={cfg.ram} onChange={set("ram")} placeholder="e.g. 128 GB" /></Field>
          <Field label="Storage"><Input value={cfg.storage} onChange={set("storage")} placeholder="e.g. 2 × 2 TB NVMe, RAID 1" /></Field>
          <Field label="GPU">
            <Select value={cfg.gpu} onChange={set("gpu")}>
              {["None", "1 GPU", "2 GPUs", "4 GPUs", "8 GPUs", "Not sure, advise me"].map((g) => <option key={g}>{g}</option>)}
            </Select>
          </Field>
          <Field label="Location">
            <Select value={cfg.location} onChange={set("location")}>
              <option value="">No preference</option>
              {locations.filter((l) => l.status === "live").map((l) => <option key={l.code} value={`${l.city}, ${l.country}`}>{l.city}, {l.country}</option>)}
            </Select>
          </Field>
          <Field label="Term">
            <Select value={cfg.term} onChange={set("term")}>{["1 month", "6 months", "12 months", "24 months", "36 months"].map((t) => <option key={t}>{t}</option>)}</Select>
          </Field>
          <Field label="Quantity"><Input type="number" min={1} max={500} value={cfg.quantity} onChange={set("quantity")} /></Field>
        </fieldset>
      }
    />
  );
}
