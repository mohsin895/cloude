"use client";
import * as React from "react";
import Link from "next/link";
import { Button, Select, Textarea } from "@nelsis/ui";

/* Agent console. Like the customer widget it polls (queue every 4 s, the open conversation every 3 s); it is not a WebSocket connection. */
type Row = { id: string; name: string; email: string | null; verified: boolean; topic: string | null; department: string | null; status: string; agent: string | null; started_at: string | null; unread: number };
type Queue = { waiting: Row[]; mine: Row[]; others: Row[] };
type Msg = { id: string; seq: number; sender: "customer" | "agent" | "system"; body: string; at: string; author: string | null; files: { id: string; name: string; size: number; available: boolean }[] };
type Conv = { id: string; status: string; messages: Msg[]; last_seq: number; assigned_to: string | null; topic: string | null; ticket_id: string | null; department_id: string | null; visitor: { name: string; email: string | null; verified: boolean; organization: string | null } };
type Problem = { detail?: string };

async function call<T>(path: string, init?: RequestInit): Promise<{ ok: true; data: T } | { ok: false; detail: string }> {
  try {
    const res = await fetch(`/admin/chat-api/${path}`, { cache: "no-store", ...init });
    const json = await res.json().catch(() => ({}));
    return res.ok ? { ok: true, data: json.data as T } : { ok: false, detail: (json as Problem).detail ?? "Request failed." };
  } catch { return { ok: false, detail: "Connection lost. Retrying…" }; }
}
const json = (body: unknown): RequestInit => ({ method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });

export function AgentConsole({ departments, initialOpen }: { departments: { id: string; name: string }[]; initialOpen?: string }) {
  const [presence, setPresence] = React.useState<"online" | "away" | "offline">("offline");
  const [queue, setQueue] = React.useState<Queue>({ waiting: [], mine: [], others: [] });
  const [open, setOpen] = React.useState<string | null>(initialOpen ?? null);
  const [conv, setConv] = React.useState<Conv | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [info, setInfo] = React.useState<string | null>(null);
  const [busy, setBusy] = React.useState(false);
  const last = React.useRef(0);
  const log = React.useRef<HTMLOListElement>(null);

  const refreshQueue = React.useCallback(async () => { const r = await call<Queue>("queue"); if (r.ok) setQueue(r.data); }, []);
  React.useEffect(() => { refreshQueue(); const t = setInterval(() => document.visibilityState === "visible" && refreshQueue(), 4000); return () => clearInterval(t); }, [refreshQueue]);

  // Heartbeat: an agent counts as online only while this page keeps telling the API so.
  React.useEffect(() => {
    if (presence === "offline") { call("presence", json({ status: "offline" })); return; }
    const beat = () => call("presence", json({ status: presence }));
    beat(); const t = setInterval(beat, 30000);
    const off = () => navigator.sendBeacon?.("/admin/chat-api/presence", new Blob([JSON.stringify({ status: "offline" })], { type: "application/json" }));
    window.addEventListener("pagehide", off);
    return () => { clearInterval(t); window.removeEventListener("pagehide", off); };
  }, [presence]);

  const load = React.useCallback(async (id: string, reset: boolean) => {
    const r = await call<Conv>(`show?id=${id}&after=${reset ? 0 : last.current}`);
    if (!r.ok) { setError(r.detail); return; }
    last.current = Math.max(reset ? 0 : last.current, r.data.last_seq);
    setConv((prev) => (reset || !prev || prev.id !== id ? r.data : { ...r.data, messages: [...prev.messages.filter((m) => !r.data.messages.some((n) => n.id === m.id)), ...r.data.messages] }));
  }, []);
  React.useEffect(() => {
    if (!open) { setConv(null); return; }
    setError(null); last.current = 0; load(open, true);
    const t = setInterval(() => document.visibilityState === "visible" && load(open, false), 3000);
    return () => clearInterval(t);
  }, [open, load]);
  React.useEffect(() => { log.current?.scrollTo({ top: log.current.scrollHeight }); }, [conv?.messages.length]);

  const act = async (op: string, body?: unknown) => {
    if (!open) return;
    setBusy(true); setError(null); setInfo(null);
    const r = await call<{ number?: string }>(`${op}?id=${open}`, json(body ?? {}));
    setBusy(false);
    if (!r.ok) { setError(r.detail); return; }
    if (op === "ticket") setInfo(`Ticket ${r.data.number} created from this chat.`);
    await Promise.all([load(open, true), refreshQueue()]);
  };
  const send = async (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault();
    if (!open) return;
    const form = e.currentTarget; const f = new FormData(form);
    if (!String(f.get("body") ?? "").trim() && !f.getAll("files").some((x) => x instanceof File && x.size > 0)) return;
    setBusy(true); setError(null);
    const r = await call<unknown>(`messages?id=${open}`, { method: "POST", body: f });
    setBusy(false);
    if (!r.ok) { setError(r.detail); return; }
    form.reset(); load(open, false);
  };

  const list = (title: string, rows: Row[], testid: string) => (
    <section aria-label={title}><h3 className="type-overline mb-1 px-1 text-ink-subtle">{title} ({rows.length})</h3>
      <ul className="mb-4 flex flex-col gap-1" data-testid={testid}>{rows.map((c) => (
        <li key={c.id}><button type="button" onClick={() => setOpen(c.id)} className={`w-full rounded-md border px-3 py-2 text-left hover:bg-surface-sunken ${open === c.id ? "border-primary bg-primary-soft" : "border-line bg-surface"}`}>
          <span className="type-label block text-ink">{c.name}{c.verified ? <span className="type-body-sm ml-1 font-normal text-success">signed in</span> : null}{c.unread ? <span className="ml-2 rounded-full bg-danger px-2 text-[11px] text-ink-inverse">{c.unread}</span> : null}</span>
          <span className="type-body-sm block text-ink-muted">{c.department ?? "Any department"}{c.agent ? ` · ${c.agent}` : ""}</span></button></li>
      ))}{rows.length === 0 ? <li className="type-body-sm px-1 text-ink-subtle">None</li> : null}</ul></section>
  );
  const mine = conv?.status === "active" && queue.mine.some((c) => c.id === conv.id);

  return (
    <div className="grid gap-6 lg:grid-cols-[280px_1fr]">
      <aside>
        <label className="type-label mb-3 flex items-center gap-2 text-ink">Your status
          <Select value={presence} onChange={(e) => setPresence(e.currentTarget.value as typeof presence)} aria-label="Your chat status" data-testid="presence"><option value="offline">Offline</option><option value="online">Online</option><option value="away">Away</option></Select></label>
        <p className="type-body-sm mb-4 text-ink-muted">{presence === "online" ? "Visitors can start chats. Keep this page open." : "Go online to receive chats. Visitors see the offline form when nobody is online."}</p>
        {list("Waiting", queue.waiting, "chat-waiting")}{list("Your chats", queue.mine, "chat-mine")}{queue.others.length ? list("Other agents", queue.others, "chat-others") : null}
        <Link href="/admin/chat/history" className="type-body-sm text-primary hover:underline">Chat history</Link>
      </aside>
      <section aria-label="Conversation" className="flex min-h-[420px] flex-col rounded-xl border border-line bg-surface">
        {!conv ? <p className="type-body-md m-auto p-8 text-ink-muted">{open ? "Loading…" : "Select a chat from the list."}</p> : (
          <>
            <header className="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
              <div><p className="type-label text-ink">{conv.visitor.name}{conv.visitor.verified ? <span className="type-body-sm ml-2 font-normal text-success">Signed-in customer{conv.visitor.organization ? ` · ${conv.visitor.organization}` : ""}</span> : <span className="type-body-sm ml-2 font-normal text-warning">Visitor: identity not verified</span>}</p>
                <p className="type-body-sm text-ink-muted">{conv.visitor.email ?? "no email given"}{conv.topic ? ` · ${conv.topic}` : ""} · {conv.status}</p></div>
              <div className="flex flex-wrap gap-2">
                {conv.status === "waiting" ? <Button size="sm" loading={busy} onClick={() => act("claim")}>Take this chat</Button> : null}
                {conv.status !== "ended" && mine ? <Button size="sm" variant="ghost" loading={busy} onClick={() => window.confirm("End this chat?") && act("end")}>End chat</Button> : null}
                {conv.ticket_id ? <Link className="type-label text-primary hover:underline" href={`/admin/support/${conv.ticket_id}`}>Open ticket</Link> : <Button size="sm" variant="secondary" loading={busy} onClick={() => act("ticket")}>Convert to ticket</Button>}
              </div>
            </header>
            {conv.status === "active" && mine ? (
              <div className="flex items-center gap-2 border-b border-line px-4 py-2"><label className="type-body-sm text-ink-muted" htmlFor="xfer">Transfer to</label>
                <Select id="xfer" defaultValue="" onChange={(e) => { const v = e.currentTarget.value; e.currentTarget.value = ""; if (v && window.confirm("Transfer this chat to that department's queue?")) act("transfer", { department_id: v, reason: "Transferred by agent" }); }}><option value="">Choose department…</option>{departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}</Select></div>
            ) : null}
            <ol ref={log} className="flex max-h-[50vh] min-h-48 flex-1 flex-col gap-2 overflow-y-auto p-4" aria-live="polite" aria-label="Messages">
              {conv.messages.map((m) => (
                <li key={m.id} data-testid="agent-chat-message" className={m.sender === "system" ? "type-body-sm self-center text-ink-subtle" : `max-w-[80%] rounded-lg px-3 py-2 ${m.sender === "agent" ? "self-end bg-primary-soft" : "self-start bg-surface-sunken"}`}>
                  {m.sender !== "system" ? <span className="type-body-sm block text-ink-muted">{m.author ?? (m.sender === "agent" ? "Agent" : conv.visitor.name)}</span> : null}
                  <span className="type-body-md whitespace-pre-wrap break-words text-ink">{m.body}</span>
                  {m.files.map((f) => <span key={f.id} className="type-body-sm mt-1 block">{f.available ? <a className="text-primary underline" href={`/admin/chat-api/file?id=${conv.id}&file=${f.id}`} download>{f.name}</a> : <span className="text-ink-muted">{f.name} · not available (still being checked, or blocked)</span>}</span>)}
                </li>
              ))}
            </ol>
            {error ? <p role="alert" className="type-body-sm px-4 pb-2 text-danger">{error}</p> : null}
            {info ? <p role="status" className="type-body-sm px-4 pb-2 text-ink">{info}</p> : null}
            {conv.status === "active" && mine ? (
              <form onSubmit={send} className="flex flex-col gap-2 border-t border-line p-3">
                <Textarea name="body" rows={2} maxLength={4000} aria-label="Reply" placeholder="Reply to the visitor" data-testid="agent-reply" />
                <div className="flex items-center justify-between gap-2"><input type="file" name="files" multiple aria-label="Attach files" className="type-body-sm text-ink-muted" /><Button type="submit" loading={busy}>Send</Button></div>
              </form>
            ) : null}
          </>
        )}
      </section>
    </div>
  );
}
