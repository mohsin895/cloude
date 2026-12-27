"use client";
import * as React from "react";
import Link from "next/link";
import { Button, Textarea } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import type { ProposalCard, SourceCard } from "@/lib/ai/types";
import { assistantChat, assistantDecide } from "./actions";

type Msg = { id: string; role: "user" | "assistant"; body: string; sources?: SourceCard[]; proposals?: ProposalCard[] };

const SUGGESTIONS = ["Which server plan fits a small online shop?", "Why is my latest invoice this amount?", "My website shows an SSL error. What should I check?", "How do I point my domain to my server?"];

const FIELD_LABEL: Record<string, string> = { subject: "Subject", message: "Message", priority: "Priority", department_id: "Department", service_id: "Related service" };

function ProposalView({ p, onDone }: { p: ProposalCard; onDone: (id: string, status: string, note: string) => void }) {
  const [pending, start] = React.useTransition();
  const [error, setError] = React.useState<string | null>(null);
  const open = p.status === "proposed";
  const decide = (approve: boolean) => start(async () => {
    setError(null);
    const r = await assistantDecide(p.id, approve);
    if (!r.ok) return setError(r.detail);
    onDone(p.id, r.data.status, r.data.status === "executed" ? `Ticket ${r.data.outcome?.number ?? ""} opened. You can follow it under Support.` : "Cancelled. Nothing was created.");
  });
  const params = Object.entries(p.params ?? {}).filter(([k]) => FIELD_LABEL[k] && k !== "department_id" && k !== "service_id");
  return (
    <div className="mt-3 rounded-lg border border-line bg-surface-subtle p-4" data-testid="ai-proposal">
      <p className="type-label text-ink">Ready to submit — please review</p>
      <p className="type-body-sm mt-1 text-ink">{p.summary}</p>
      <dl className="type-body-sm mt-2 grid gap-1 text-ink-muted">
        {params.map(([k, v]) => <div key={k}><dt className="inline font-medium text-ink">{FIELD_LABEL[k]}: </dt><dd className="inline whitespace-pre-wrap">{String(v)}</dd></div>)}
      </dl>
      {open ? (
        <div className="mt-3 flex flex-wrap items-center gap-2">
          <Button size="sm" loading={pending} onClick={() => decide(true)} data-testid="ai-confirm">Submit ticket</Button>
          <Button size="sm" variant="ghost" disabled={pending} onClick={() => decide(false)}>Cancel</Button>
          <span className="type-body-sm text-ink-muted">Nothing is created until you submit.</span>
        </div>
      ) : <p className="type-body-sm mt-2 text-ink-muted" data-testid="ai-proposal-status">{p.status === "executed" ? "Submitted." : p.status === "rejected" ? "Cancelled." : p.status}</p>}
      {error ? <p role="alert" className="type-body-sm mt-2 text-danger">{error}</p> : null}
    </div>
  );
}

export function AssistantChat({ available, reason, disclaimer }: { available: boolean; reason: string | null; disclaimer: string }) {
  const [msgs, setMsgs] = React.useState<Msg[]>([]);
  const [text, setText] = React.useState("");
  const [conv, setConv] = React.useState<string | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [pending, start] = React.useTransition();
  const end = React.useRef<HTMLDivElement>(null);
  React.useEffect(() => { end.current?.scrollIntoView({ block: "end" }); }, [msgs, pending]);

  const send = (value: string) => {
    const body = value.trim();
    if (!body || pending) return;
    setError(null);
    setText("");
    setMsgs((m) => [...m, { id: `u${m.length}`, role: "user", body }]);
    start(async () => {
      const r = await assistantChat(conv, body);
      if (!r.ok) {
        setError(r.code === "ai.limit_reached" ? "The assistant has reached its usage limit for now. Please try again later, or open a support ticket." : r.detail);
        return;
      }
      setConv(r.data.conversation_id);
      setMsgs((m) => [...m, { id: r.data.message.id, role: "assistant", body: r.data.message.body, sources: r.data.message.sources, proposals: r.data.proposals }]);
    });
  };
  const decided = (id: string, status: string, note: string) => setMsgs((m) => [...m.map((x) => ({ ...x, proposals: x.proposals?.map((p) => (p.id === id ? { ...p, status } : p)) })), { id: `n${id}`, role: "assistant" as const, body: note }]);

  if (!available) {
    return <Notice tone="warning">The assistant is not available right now{reason ? "" : ""}. You can still search the <Link href="/knowledge-base" className="text-primary underline">knowledge base</Link> or <Link href="/account/support/new" className="text-primary underline">open a support ticket</Link>.</Notice>;
  }
  return (
    <div className="flex max-w-3xl flex-col gap-4">
      <Notice tone="info">{disclaimer} Do not paste passwords, keys or card numbers.</Notice>
      <div className="flex min-h-72 flex-col gap-3 rounded-xl border border-line bg-surface p-4" role="log" aria-live="polite" aria-label="Conversation with the assistant" data-testid="ai-log">
        {msgs.length === 0 ? (
          <div>
            <p className="type-body text-ink-muted">Ask about plans and pricing, your invoices, a technical problem or how to set something up.</p>
            <div className="mt-3 flex flex-wrap gap-2">{SUGGESTIONS.map((s) => <button key={s} type="button" onClick={() => send(s)} className="type-body-sm rounded-full border border-line px-3 py-1.5 text-ink hover:bg-surface-subtle">{s}</button>)}</div>
          </div>
        ) : msgs.map((m) => (
          <div key={m.id} className={m.role === "user" ? "self-end" : "self-start"} data-testid={`ai-${m.role}`}>
            <p className="type-body-sm mb-1 text-ink-muted">{m.role === "user" ? "You" : "Assistant"}</p>
            <div className={`type-body max-w-2xl whitespace-pre-wrap rounded-xl px-4 py-3 ${m.role === "user" ? "bg-primary text-on-primary" : "bg-surface-subtle text-ink"}`}>{m.body}</div>
            {m.sources?.length ? <p className="type-body-sm mt-1 text-ink-muted">Sources: {m.sources.map((s, i) => <React.Fragment key={s.slug}>{i ? ", " : ""}<Link href={s.path} className="text-primary underline" target="_blank">{s.title}</Link></React.Fragment>)}</p> : null}
            {m.proposals?.map((p) => <ProposalView key={p.id} p={p} onDone={decided} />)}
          </div>
        ))}
        {pending ? <p className="type-body-sm text-ink-muted" role="status">The assistant is thinking…</p> : null}
        <div ref={end} />
      </div>
      {error ? <Notice tone="danger">{error}</Notice> : null}
      <form className="flex flex-col gap-2" onSubmit={(e) => { e.preventDefault(); send(text); }}>
        <Textarea name="message" aria-label="Your message" value={text} onChange={(e) => setText(e.currentTarget.value)} rows={3} maxLength={4000} placeholder="Type your question…" onKeyDown={(e) => { if (e.key === "Enter" && (e.metaKey || e.ctrlKey)) { e.preventDefault(); send(text); } }} />
        <div className="flex items-center gap-3"><Button type="submit" loading={pending} disabled={!text.trim()}>Send</Button><span className="type-body-sm text-ink-muted">Ctrl+Enter to send</span></div>
      </form>
    </div>
  );
}
