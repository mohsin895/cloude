"use client";
import * as React from "react";
import { Button, Select, Textarea } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { INSIGHT_KINDS, type InsightResult, type ProposalCard } from "@/lib/ai/types";
import { explainLog, runInsight, staffAiChat } from "./actions";

type Msg = { id: string; role: "user" | "assistant"; body: string; proposals?: ProposalCard[] };

export function StaffCopilot({ adminAvailable, infraAvailable, permissions, canApprove }: { adminAvailable: boolean; infraAvailable: boolean; permissions: string[]; canApprove: boolean }) {
  const [audience, setAudience] = React.useState<"admin" | "infra">(adminAvailable ? "admin" : "infra");
  const [msgs, setMsgs] = React.useState<Msg[]>([]);
  const [text, setText] = React.useState("");
  const [conv, setConv] = React.useState<string | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [pending, start] = React.useTransition();
  const available = audience === "admin" ? adminAvailable : infraAvailable;
  const send = () => {
    const body = text.trim();
    if (!body || pending) return;
    setText(""); setError(null);
    setMsgs((m) => [...m, { id: `u${m.length}`, role: "user", body }]);
    start(async () => {
      const r = await staffAiChat(conv, body, audience);
      if (!r.ok) return setError(r.detail);
      setConv(r.data.conversation_id);
      setMsgs((m) => [...m, { id: r.data.message.id, role: "assistant", body: r.data.message.body, proposals: r.data.proposals }]);
    });
  };
  return (
    <section aria-labelledby="copilot-h" className="mb-8">
      <h2 id="copilot-h" className="type-heading-sm mb-1 text-ink">Ask the copilot</h2>
      <p className="type-body-sm mb-3 text-ink-muted">It reads the same data your permissions allow and explains it. Anything that would change something becomes a proposal in the approvals queue; it cannot run commands.</p>
      <div className="mb-3 max-w-xs"><Select aria-label="Assistant" value={audience} onChange={(e) => { setAudience(e.currentTarget.value as "admin" | "infra"); setConv(null); setMsgs([]); }}>
        <option value="admin">Business assistant</option><option value="infra">Infrastructure assistant</option></Select></div>
      {!available ? <Notice tone="warning">No model is assigned to the {audience === "admin" ? "business" : "infrastructure"} assistant. An administrator can set one up under Configuration. The insight figures below still work.</Notice> : (
        <div className="max-w-3xl">
          <div className="mb-3 flex min-h-40 flex-col gap-3 rounded-xl border border-line bg-surface p-4" role="log" aria-live="polite" data-testid="staff-ai-log">
            {msgs.length === 0 ? <p className="type-body-sm text-ink-muted">{audience === "admin" ? "For example: “Which customers look at risk of leaving?” or “Summarise the support queue.”" : "For example: “Any unusual CPU on server …?” or “Which servers are close to their limits?”"}</p> : msgs.map((m) => (
              <div key={m.id} className={m.role === "user" ? "self-end" : "self-start"}>
                <p className="type-body-sm mb-1 text-ink-muted">{m.role === "user" ? "You" : "Copilot"}</p>
                <div className={`type-body max-w-2xl whitespace-pre-wrap rounded-xl px-4 py-3 ${m.role === "user" ? "bg-primary text-on-primary" : "bg-surface-subtle text-ink"}`}>{m.body}</div>
                {m.proposals?.map((p) => <p key={p.id} className="type-body-sm mt-2 rounded-lg border border-line bg-surface-subtle p-3 text-ink" data-testid="staff-ai-proposal">Proposal waiting for a decision: {p.summary}{canApprove ? <> — <a className="text-primary underline" href="/admin/ai/approvals">review in Approvals</a></> : " (someone with approval rights must decide)"}</p>)}
              </div>
            ))}
            {pending ? <p className="type-body-sm text-ink-muted" role="status">Thinking…</p> : null}
          </div>
          {error ? <Notice tone="danger" className="mb-3">{error}</Notice> : null}
          <form onSubmit={(e) => { e.preventDefault(); send(); }} className="flex flex-col gap-2">
            <Textarea aria-label="Your message" value={text} onChange={(e) => setText(e.currentTarget.value)} rows={3} maxLength={4000} />
            <div><Button type="submit" loading={pending} disabled={!text.trim()}>Send</Button></div>
          </form>
        </div>
      )}
      <Insights permissions={permissions} />
      {permissions.includes("services.view") && infraAvailable ? <LogExplainer /> : null}
    </section>
  );
}

function Insights({ permissions }: { permissions: string[] }) {
  const kinds = INSIGHT_KINDS.filter((k) => permissions.includes(k.permission));
  const [kind, setKind] = React.useState(kinds[0]?.value ?? "");
  const [res, setRes] = React.useState<InsightResult | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [pending, start] = React.useTransition();
  if (!kinds.length) return null;
  return (
    <div className="mt-8 max-w-3xl" data-testid="insights">
      <h2 className="type-heading-sm mb-1 text-ink">Insights</h2>
      <p className="type-body-sm mb-3 text-ink-muted">Figures are computed from the database by fixed rules and statistics. A model only writes the short summary, and the raw figures are always shown. Indicators are not predictions.</p>
      <div className="flex flex-wrap items-end gap-2">
        <div className="min-w-56"><Select aria-label="Insight" value={kind} onChange={(e) => setKind(e.currentTarget.value)}>{kinds.map((k) => <option key={k.value} value={k.value}>{k.label}</option>)}</Select></div>
        <Button loading={pending} onClick={() => start(async () => { setError(null); const r = await runInsight(kind, true); if (r.ok) setRes(r.data); else setError(r.detail); })}>Generate</Button>
      </div>
      <p className="type-body-sm mt-1 text-ink-muted">{kinds.find((k) => k.value === kind)?.help}</p>
      {error ? <Notice tone="danger" className="mt-3">{error}</Notice> : null}
      {res ? (
        <div className="mt-4 rounded-xl border border-line bg-surface p-4">
          {res.summary ? <p className="type-body whitespace-pre-wrap text-ink" data-testid="insight-summary">{res.summary}</p> : null}
          <p className="type-body-sm mt-2 text-ink-muted">{res.note}</p>
          <details className="mt-3"><summary className="type-label cursor-pointer text-ink">Figures</summary><pre className="type-body-sm mt-2 max-h-96 overflow-auto rounded-lg bg-surface-subtle p-3 text-ink">{JSON.stringify(res.metrics, null, 2)}</pre></details>
        </div>
      ) : null}
    </div>
  );
}

function LogExplainer() {
  const [text, setText] = React.useState("");
  const [out, setOut] = React.useState<{ explanation: string; redactions: number; note: string } | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [pending, start] = React.useTransition();
  return (
    <div className="mt-8 max-w-3xl">
      <h2 className="type-heading-sm mb-1 text-ink">Explain an error log</h2>
      <p className="type-body-sm mb-3 text-ink-muted">Paste an excerpt. Secrets and personal data are removed before it is sent to the model. Commands in the answer are suggestions for you to review; nothing is run.</p>
      <Textarea aria-label="Log excerpt" value={text} onChange={(e) => setText(e.currentTarget.value)} rows={6} maxLength={6000} />
      <div className="mt-2"><Button loading={pending} disabled={text.trim().length < 10} onClick={() => start(async () => { setError(null); const r = await explainLog(text); if (r.ok) setOut(r.data); else setError(r.detail); })}>Explain</Button></div>
      {error ? <Notice tone="danger" className="mt-3">{error}</Notice> : null}
      {out ? <div className="mt-4 rounded-xl border border-line bg-surface p-4"><p className="type-body whitespace-pre-wrap text-ink" data-testid="log-explanation">{out.explanation}</p><p className="type-body-sm mt-2 text-ink-muted">{out.redactions} item(s) removed before sending. {out.note}</p></div> : null}
    </div>
  );
}
