"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button } from "@nelsis/ui";
import { staffMutate } from "@/app/admin/(console)/catalog/actions";

/** Issues a new webhook secret for a transactional provider account and shows the URL once. Rotating replaces the old URL. */
export function EmailWebhookUrl({ accountId, configured }: { accountId: string; configured: boolean }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  const [url, setUrl] = React.useState<string | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  return (
    <div className="flex flex-col gap-2">
      <Button type="button" size="sm" variant="secondary" loading={pending} onClick={() => {
        if (configured && !window.confirm("Create a new webhook URL? The old one stops working.")) return;
        start(async () => {
          const r = await staffMutate("email", `transactional-accounts/${accountId}/webhook-secret`, "POST");
          if (r.status === "ok") { setUrl(String((r.data as { url?: string })?.url ?? "")); setError(null); router.refresh(); } else setError(r.message ?? "Failed.");
        });
      }}>{configured ? "Rotate webhook URL" : "Create webhook URL"}</Button>
      {url ? <div role="status" className="rounded-md border border-line bg-surface-sunken p-2"><p className="type-body-sm text-ink-muted">Register this HTTPS URL at the provider. It is shown once and cannot be read again.</p><p className="type-mono-sm break-all text-ink" data-testid="webhook-url">{url}</p></div> : null}
      {error ? <span role="alert" className="type-body-sm text-danger">{error}</span> : null}
    </div>
  );
}
