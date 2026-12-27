"use client";
import * as React from "react";
import { Button, Field, Input, Select, Textarea } from "@nelsis/ui";
import { checkFiles } from "@/components/support/AttachmentPicker";

/* Live chat. Messages travel by short polling (about every 3 seconds while the panel is open and the tab visible), not
   WebSockets. The browser only talks to this site's /api/support routes; the conversation token stays in an httpOnly cookie. */

type Options = { departments: { id: string; name: string }[]; chat: { enabled: boolean; online: boolean }; form_token: string };
type Msg = { id: string; seq: number; sender: "customer" | "agent" | "system"; body: string; at: string; author: string | null; files: { id: string; name: string; size: number; available: boolean }[] };
type View = { messages: Msg[]; status: string; agent: string | null; ended_by: string | null; rating: number | null; last_seq: number };
type Problem = { detail?: string; errors?: Record<string, string[]> };

const POLL_MS = 3000;
const MIN_FILL_MS = 3500;
const LIVE = new Set(["waiting", "active"]);

async function call<T>(path: string, init?: RequestInit): Promise<{ ok: true; data: T } | { ok: false; status: number; problem: Problem }> {
  try {
    const res = await fetch(`/api/support/${path}`, { cache: "no-store", ...init });
    const json = await res.json().catch(() => ({}));
    return res.ok ? { ok: true, data: json.data as T } : { ok: false, status: res.status, problem: json as Problem };
  } catch {
    return { ok: false, status: 0, problem: { detail: "You appear to be offline. Check your connection and try again." } };
  }
}

export function ChatWidget() {
  const [open, setOpen] = React.useState(false);
  const [options, setOptions] = React.useState<Options | null>(null);
  const [view, setView] = React.useState<View | null>(null);
  const [mode, setMode] = React.useState<"form" | "chat" | "offline" | "sent">("form");
  const [error, setError] = React.useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = React.useState<Record<string, string>>({});
  const [busy, setBusy] = React.useState(false);
  const [ready, setReady] = React.useState(false);
  const loaded = React.useRef(false);
  const lastSeq = React.useRef(0);
  const log = React.useRef<HTMLOListElement>(null);

  const apply = React.useCallback((v: View) => {
    lastSeq.current = Math.max(lastSeq.current, v.last_seq);
    setView((prev) => ({ ...v, messages: [...(prev?.messages ?? []).filter((m) => !v.messages.some((n) => n.id === m.id)), ...v.messages] }));
  }, []);

  // Opening: load options (and a fresh anti-bot token). If a conversation is still live in this browser, resume it.
  React.useEffect(() => {
    if (!open || loaded.current) return;
    loaded.current = true;
    let alive = true;
    (async () => {
      const o = await call<Options>("options");
      if (!o.ok) { loaded.current = false; if (alive) setError(o.problem.detail ?? "Support is temporarily unavailable."); return; }
      setOptions(o.data); // applied even if the panel was minimised meanwhile, so reopening does not fetch again
      let resume = false;
      try { resume = sessionStorage.getItem("ncl_chat_active") === "1"; } catch { /* storage unavailable */ }
      if (resume) {
        const v = await call<View>("chat/poll?after=0");
        if (alive && v.ok) { lastSeq.current = 0; apply(v.data); setMode("chat"); } else { try { sessionStorage.removeItem("ncl_chat_active"); } catch { /* ignore */ } }
      }
    })();
    return () => { alive = false; };
  }, [open, apply]);

  // The anti-bot token must be a few seconds old before the API accepts it, so the submit button waits for that.
  // (A separate effect: the one above re-runs when options arrive, which would cancel a timer started inside it.)
  React.useEffect(() => {
    if (!options) return;
    setReady(false);
    const t = setTimeout(() => setReady(true), MIN_FILL_MS);
    return () => clearTimeout(t);
  }, [options]);

  // Polling while a conversation is live.
  React.useEffect(() => {
    if (!open || mode !== "chat" || !view || !LIVE.has(view.status)) return;
    const tick = async () => {
      if (document.visibilityState !== "visible") return;
      const r = await call<View>(`chat/poll?after=${lastSeq.current}`);
      if (r.ok) apply(r.data);
    };
    const t = setInterval(tick, POLL_MS);
    return () => clearInterval(t);
  }, [open, mode, view?.status, apply]); // eslint-disable-line react-hooks/exhaustive-deps

  React.useEffect(() => { log.current?.scrollTo({ top: log.current.scrollHeight }); }, [view?.messages.length]);

  const fail = (p: Problem) => {
    setError(p.detail ?? "Something went wrong.");
    setFieldErrors(Object.fromEntries(Object.entries(p.errors ?? {}).map(([k, v]) => [k, v[0]])));
  };

  async function start(e: React.FormEvent<HTMLFormElement>, offline: boolean) {
    e.preventDefault();
    setBusy(true); setError(null); setFieldErrors({});
    const f = new FormData(e.currentTarget);
    const body: Record<string, string> = { form_token: options?.form_token ?? "" };
    f.forEach((v, k) => { if (typeof v === "string" && v) body[k] = v; });
    const r = await call<View & { id: string }>(offline ? "chat/offline" : "chat/start", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) });
    setBusy(false);
    if (!r.ok) {
      if (r.problem && (r as { problem: { code?: string } }).problem.code === "chat.offline") { setMode("offline"); setOptions((o) => (o ? { ...o, chat: { ...o.chat, online: false } } : o)); }
      fail(r.problem); return;
    }
    if (offline) { setMode("sent"); return; }
    try { sessionStorage.setItem("ncl_chat_active", "1"); } catch { /* ignore */ }
    lastSeq.current = 0; setView(null); apply(r.data); setMode("chat");
  }

  async function send(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const form = e.currentTarget;
    const f = new FormData(form);
    const files = f.getAll("files").filter((x): x is File => x instanceof File && x.size > 0);
    const text = String(f.get("body") ?? "").trim();
    if (!text && !files.length) return;
    const problem = checkFiles(files);
    if (problem || files.length > 3) { setError(problem ?? "Attach at most 3 files to a chat message."); return; }
    setBusy(true); setError(null);
    const r = await call<View>(`chat/send?after=${lastSeq.current}`, { method: "POST", body: f });
    setBusy(false);
    if (!r.ok) { fail(r.problem); return; }
    form.reset();
    apply(r.data);
  }

  async function end() {
    const r = await call<unknown>("chat/end", { method: "POST" });
    if (!r.ok) { fail(r.problem); return; }
    const v = await call<View>(`chat/poll?after=${lastSeq.current}`);
    if (v.ok) apply(v.data);
    try { sessionStorage.removeItem("ncl_chat_active"); } catch { /* ignore */ }
  }

  async function rate(n: number) {
    const r = await call<unknown>("chat/rate", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ rating: n }) });
    if (r.ok) setView((v) => (v ? { ...v, rating: n } : v)); else fail(r.problem);
  }

  const online = options?.chat.online ?? false;
  const err = (k: string) => fieldErrors[k];
  const finished = view ? !LIVE.has(view.status) : false;

  return (
    <div className="fixed bottom-4 right-4 z-40 flex flex-col items-end gap-3 print:hidden">
      {open ? (
        <section aria-label="Live chat with support" data-testid="chat-panel" className="flex max-h-[min(640px,calc(100dvh-6rem))] w-[min(380px,calc(100vw-2rem))] flex-col overflow-hidden rounded-xl border border-line bg-surface shadow-lg">
          <header className="flex items-center justify-between gap-2 bg-primary px-4 py-3 text-on-primary">
            <div><h2 className="type-label">NELSIS Support</h2><p className="type-body-sm opacity-90" data-testid="chat-status">{mode === "chat" ? (view?.status === "active" ? `Chatting with ${view.agent ?? "an agent"}` : finished ? "Chat ended" : "Waiting for an agent…") : options ? (online ? "Agents are online" : "No agent online right now") : "Loading…"}</p></div>
            <button type="button" onClick={() => setOpen(false)} aria-label="Minimise chat" className="rounded-md px-2 py-1 hover:bg-white/15">–</button>
          </header>

          {mode === "chat" && view ? (
            <>
              <ol ref={log} className="flex min-h-48 flex-1 flex-col gap-2 overflow-y-auto p-4" aria-live="polite" aria-label="Messages">
                {view.messages.map((m) => (
                  <li key={m.id} data-testid="chat-message" className={m.sender === "system" ? "type-body-sm self-center text-ink-subtle" : `max-w-[85%] rounded-lg px-3 py-2 ${m.sender === "customer" ? "self-end bg-primary-soft text-ink" : "self-start bg-surface-sunken text-ink"}`}>
                    {m.sender === "agent" && m.author ? <span className="type-body-sm block text-ink-muted">{m.author}</span> : null}
                    <span className="type-body-md whitespace-pre-wrap break-words">{m.body}</span>
                    {m.files.map((f) => <span key={f.id} className="type-body-sm mt-1 block">{f.available ? <a className="text-primary underline" href={`/api/support/chat/file?id=${f.id}`} download>{f.name}</a> : <span className="text-ink-muted">{f.name} · being checked</span>}</span>)}
                  </li>
                ))}
              </ol>
              {error ? <p role="alert" className="type-body-sm px-4 pb-2 text-danger">{error}</p> : null}
              {finished ? (
                <div className="border-t border-line p-4">
                  {view.rating ? <p className="type-body-md text-ink">Thanks for rating us {view.rating}/5.</p> : (
                    <div><p className="type-label mb-2 text-ink">How was this chat?</p><div className="flex gap-2">{[1, 2, 3, 4, 5].map((n) => <button key={n} type="button" onClick={() => rate(n)} className="type-label size-9 rounded-md border border-line hover:bg-surface-sunken" aria-label={`${n} out of 5`}>{n}</button>)}</div></div>
                  )}
                  <button type="button" className="type-label mt-3 text-primary underline" onClick={() => { setView(null); setMode("form"); lastSeq.current = 0; setOptions(null); setReady(false); }}>Start a new chat</button>
                </div>
              ) : (
                <form onSubmit={send} className="flex flex-col gap-2 border-t border-line p-3">
                  <Textarea name="body" rows={2} maxLength={4000} placeholder="Type your message" aria-label="Message" />
                  <div className="flex items-center justify-between gap-2">
                    <input type="file" name="files" multiple aria-label="Attach files" className="type-body-sm max-w-[55%] text-ink-muted" />
                    <div className="flex gap-2"><Button type="button" variant="ghost" onClick={end}>End</Button><Button type="submit" loading={busy}>Send</Button></div>
                  </div>
                </form>
              )}
            </>
          ) : mode === "sent" ? (
            <div className="p-5"><p className="type-heading-sm text-ink">Message received</p><p className="type-body-md mt-2 text-ink-muted">We will reply by email. If it was flagged by our spam checks, it may take longer for a person to see it.</p></div>
          ) : !options ? (
            <div className="p-5">{error ? <p role="alert" className="type-body-md text-danger">{error}</p> : <p className="type-body-md text-ink-muted">Loading…</p>}</div>
          ) : !options.chat.enabled ? (
            <div className="p-5"><p className="type-body-md text-ink-muted">Live chat is not available. Please <a className="text-primary underline" href="/contact?topic=support">contact support</a>.</p></div>
          ) : (
            <form onSubmit={(e) => start(e, !online || mode === "offline")} className="flex flex-col gap-3 overflow-y-auto p-4" data-testid={online && mode !== "offline" ? "chat-prechat" : "chat-offline"}>
              {!online || mode === "offline" ? <p className="type-body-sm rounded-md bg-warning-soft px-3 py-2 text-ink">Nobody is online right now. Leave a message and we will reply by email.</p> : null}
              {/* Honeypot: invisible to people, tempting to bots. Anything typed here is rejected. */}
              <div aria-hidden="true" className="absolute -left-[9999px] h-0 w-0 overflow-hidden"><label>Website<input name="website" tabIndex={-1} autoComplete="off" /></label></div>
              <Field label="Your name" error={err("name")}><Input name="name" required minLength={2} maxLength={120} autoComplete="name" /></Field>
              <Field label="Email" error={err("email")} hint="Signed-in customers can leave this blank."><Input name="email" type="email" autoComplete="email" /></Field>
              <Field label="Department" error={err("department_id")}><Select name="department_id" required>{options.departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}</Select></Field>
              {!online || mode === "offline" ? <Field label="Subject" error={err("subject")}><Input name="subject" required minLength={4} maxLength={200} /></Field> : null}
              <Field label="How can we help?" error={err("message")}><Textarea name="message" rows={4} required minLength={online ? 2 : 10} maxLength={4000} /></Field>
              {error ? <p role="alert" className="type-body-sm text-danger">{error}</p> : null}
              <Button type="submit" loading={busy} disabled={!ready}>{!ready ? "One moment…" : online && mode !== "offline" ? "Start chat" : "Send message"}</Button>
              <p className="type-body-sm text-ink-subtle">Never share passwords or card numbers in chat.</p>
            </form>
          )}
        </section>
      ) : null}
      <button type="button" onClick={() => setOpen((o) => !o)} aria-expanded={open} data-testid="chat-launcher" className="type-label inline-flex h-12 items-center gap-2 rounded-full bg-primary px-5 text-on-primary shadow-lg hover:opacity-90">
        {open ? "Close chat" : "Chat with us"}
      </button>
    </div>
  );
}
