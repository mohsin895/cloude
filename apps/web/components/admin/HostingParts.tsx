"use client";
import * as React from "react";
import { Button } from "@nelsis/ui";
import { webhookSecret } from "@/lib/hosting/staff-actions";

export function WebhookSecret({ server }: { server: string }) {
  const [data, setData] = React.useState<{ url: string; secret: string } | null>(null);
  const [msg, setMsg] = React.useState<string | null>(null);
  const [pending, start] = React.useTransition();
  const run = (rotate: boolean) => start(async () => {
    const r = await webhookSecret(server, rotate);
    setMsg(r.message ?? null);
    if (r.status === "ok") setData(r.data as { url: string; secret: string });
  });
  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-wrap gap-2">
        <Button type="button" variant="secondary" size="sm" loading={pending} onClick={() => run(false)}>Show webhook URL and secret</Button>
        <Button type="button" variant="ghost" size="sm" loading={pending} onClick={() => { if (window.confirm("Generate a new secret? Hook scripts using the old one stop working.")) run(true); }}>Rotate secret</Button>
      </div>
      {msg ? <p role="status" className="type-body-sm text-ink-muted">{msg}</p> : null}
      {data ? (
        <dl className="type-body-sm grid gap-1 rounded-lg bg-surface-sunken p-3">
          <dt className="text-ink-muted">URL</dt><dd className="type-mono-sm break-all">{data.url}</dd>
          <dt className="text-ink-muted">Secret</dt><dd className="type-mono-sm break-all">{data.secret}</dd>
        </dl>
      ) : null}
    </div>
  );
}
