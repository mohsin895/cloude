"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Badge, Button, Field, Input } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { staffMutate } from "@/app/admin/(console)/catalog/actions";
import { formatDateTime } from "@/lib/auth/format";
import type { StaffGateway } from "@/lib/payments/staff";

const HEALTH_TONE = { ok: "success", degraded: "warning", down: "danger", unknown: "neutral" } as const;
const HEALTH_LABEL = { ok: "Healthy", degraded: "Failing", down: "Removed from checkout", unknown: "Not checked yet" } as const;

export function HealthBadge({ status }: { status: StaffGateway["health"]["status"] }) {
  return <Badge tone={HEALTH_TONE[status]} dot>{HEALTH_LABEL[status]}</Badge>;
}

/** Health check, integration proof and the go-live gate for one online payment provider. Live mode is only ever reached here. */
export function GatewayControls({ gateway: g }: { gateway: StaffGateway }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  const [confirm, setConfirm] = React.useState("");
  const [note, setNote] = React.useState<{ tone: "success" | "danger"; text: string } | null>(null);
  const liveMissing = Object.entries(g.credential_fields.live).filter(([, f]) => f.required && !f.set).map(([, f]) => f.label);
  const checks: { ok: boolean; label: string }[] = [
    { ok: g.live_allowed_here, label: "This environment is allowed to take live payments" },
    { ok: liveMissing.length === 0, label: liveMissing.length ? `Live credentials entered (missing: ${liveMissing.join(", ")})` : "Live credentials entered" },
    { ok: Boolean(g.integration_verified_at), label: g.integration_verified_at ? `A sandbox payment was confirmed by the provider (${formatDateTime(g.integration_verified_at)})` : "A sandbox payment confirmed by the provider — none yet" },
  ];
  const run = (path: string, body?: unknown) => start(async () => {
    const r = await staffMutate("payment-gateways", `${g.code}/${path}`, "POST", body);
    setNote(r.status === "ok" ? { tone: "success", text: path === "health" ? "Health check finished." : "This method is now live." } : { tone: "danger", text: r.message ?? "Failed." });
    if (r.status === "ok") { setConfirm(""); router.refresh(); }
  });
  return (
    <div className="mt-4 flex flex-col gap-4 rounded-lg border border-line bg-surface-sunken p-4" data-testid={`gateway-controls-${g.code}`}>
      <div className="flex flex-wrap items-center gap-3">
        <HealthBadge status={g.health.status} />
        <span className="type-body-sm text-ink-muted">{g.health.checked_at ? `Checked ${formatDateTime(g.health.checked_at)}. ` : ""}{g.health.detail ?? ""}</span>
        <Button type="button" size="sm" variant="secondary" loading={pending} onClick={() => run("health")}>Run health check</Button>
      </div>
      {g.notification_url ? (
        <p className="type-body-sm text-ink-muted">Notification (webhook) URL to register with the provider: <code className="type-mono-sm break-all">{g.notification_url}</code>{g.signs_notifications === false ? " This provider does not sign its notifications, so each one is only used to ask the provider about the payment." : ""}</p>
      ) : null}
      {g.test_mode ? (
        <div className="flex flex-col gap-2">
          <p className="type-label">Before going live</p>
          <ul className="flex flex-col gap-1">{checks.map((c) => <li key={c.label} className="type-body-sm flex items-center gap-2"><Badge tone={c.ok ? "success" : "neutral"}>{c.ok ? "Done" : "To do"}</Badge>{c.label}</li>)}</ul>
          <p className="type-body-sm text-ink-muted">Going live also runs a health check with the live credentials. It takes effect only when every item is done.</p>
          <div className="flex flex-wrap items-end gap-3">
            <Field label={`Type “${g.code}” to confirm`}><Input value={confirm} onChange={(e) => setConfirm(e.target.value)} autoComplete="off" /></Field>
            <Button type="button" variant="primary" loading={pending} disabled={confirm !== g.code} onClick={() => run("go-live", { confirm })}>Go live</Button>
          </div>
        </div>
      ) : (
        <div className="flex flex-wrap items-center gap-3">
          <Badge tone="danger" dot>Live — real money</Badge><span className="type-body-sm text-ink-muted">Live since {g.live_enabled_at ? formatDateTime(g.live_enabled_at) : "—"}.</span>
          <Button type="button" size="sm" variant="ghost" loading={pending} onClick={() => {
            if (!window.confirm("Switch this method back to the sandbox? New payments will use the sandbox credentials.")) return;
            start(async () => {
              const r = await staffMutate("payment-gateways", g.code, "PATCH", { test_mode: true, enabled: false });
              setNote(r.status === "ok" ? { tone: "success", text: "Switched back to the sandbox and switched off." } : { tone: "danger", text: r.message ?? "Failed." });
              if (r.status === "ok") router.refresh();
            });
          }}>Switch back to sandbox</Button>
        </div>
      )}
      {note ? <Notice tone={note.tone}>{note.text}</Notice> : null}
    </div>
  );
}

/** Recheck with the provider, or clear a review with a written reason. */
export function PaymentActions({ id, needsReview, online }: { id: string; needsReview: boolean; online: boolean }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  const [reason, setReason] = React.useState("");
  const [note, setNote] = React.useState<{ tone: "success" | "danger"; text: string } | null>(null);
  const call = (path: string, body?: unknown, ok = "Done.") => start(async () => {
    const r = await staffMutate("payments", path, "POST", body);
    setNote(r.status === "ok" ? { tone: "success", text: ok } : { tone: "danger", text: r.message ?? "Failed." });
    if (r.status === "ok") { setReason(""); router.refresh(); }
  });
  return (
    <div className="flex flex-col gap-4">
      {online ? <div><Button type="button" variant="secondary" loading={pending} onClick={() => call(`${id}/recheck`, undefined, "Asked the provider. The payment now shows what the provider reported.")}>Ask the provider again</Button></div> : null}
      {needsReview ? (
        <div className="flex flex-col gap-2">
          <Field label="Why is this payment fine to release from review?" hint="At least 5 characters. Recorded in the audit log."><Input value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
          <div><Button type="button" loading={pending} disabled={reason.trim().length < 5} onClick={() => call(`${id}/review/clear`, { note: reason }, "Review cleared.")}>Clear review</Button></div>
        </div>
      ) : null}
      {note ? <Notice tone={note.tone}>{note.text}</Notice> : null}
    </div>
  );
}

export function RetryRefund({ id }: { id: string }) {
  const router = useRouter();
  const [pending, start] = React.useTransition();
  const [msg, setMsg] = React.useState<string | null>(null);
  return (
    <span className="inline-flex items-center gap-2">
      <Button type="button" size="sm" variant="secondary" loading={pending} onClick={() => {
        if (!window.confirm("Send this refund to the payment provider again? Only do this after the cause of the failure was fixed.")) return;
        start(async () => { const r = await staffMutate("payments", `refunds/${id}/retry`, "POST"); setMsg(r.status === "error" ? r.message ?? "Failed." : null); if (r.status === "ok") router.refresh(); });
      }}>Retry refund</Button>
      {msg ? <span role="alert" className="type-body-sm text-danger">{msg}</span> : null}
    </span>
  );
}
