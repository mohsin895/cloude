import { NextResponse, type NextRequest } from "next/server";
import { backend, backendForm, backendRaw } from "@/lib/auth/backend";
import { chatCredentials, clearChatCookie, problem, sameOrigin, setChatCookie } from "@/lib/support/chat-server";

/* Browser → this route → Laravel. The widget never sees the conversation token or the API address. */
export const dynamic = "force-dynamic";
const NO_STORE = { "Cache-Control": "no-store" };
const ID = /^[0-9a-z]{26}$/;

type Ctx = { params: Promise<{ action: string }> };

export async function GET(req: NextRequest, ctx: Ctx) {
  const { action } = await ctx.params;
  const c = chatCredentials(req);
  if (!c) return problem({ status: 404, code: "chat.no_conversation", detail: "No active conversation." });
  const headers = { "X-Chat-Token": c.token };
  if (action === "poll") {
    const after = Math.max(0, Number(req.nextUrl.searchParams.get("after") ?? 0) | 0);
    const r = await backend<unknown>(`/support/chat/${c.id}?after=${after}`, { auth: null, headers });
    if (!r.ok) { const res = problem(r.problem); if (r.status === 404) clearChatCookie(res); return res; }
    return NextResponse.json({ data: r.data }, { headers: NO_STORE });
  }
  if (action === "file") {
    const file = req.nextUrl.searchParams.get("id") ?? "";
    if (!ID.test(file)) return problem({ status: 404, code: "attachment.not_found", detail: "File not found." });
    const res = await backendRaw(`/support/chat/${c.id}/files/${file}`, { auth: null, headers });
    if (!res || !res.ok || !res.body) return problem({ status: res?.status === 404 ? 404 : 403, code: "attachment.unavailable", detail: "This file is not available." });
    return new NextResponse(res.body, { headers: { "Content-Type": "application/octet-stream", "Content-Disposition": res.headers.get("content-disposition") ?? "attachment", "X-Content-Type-Options": "nosniff", "Content-Security-Policy": "sandbox; default-src 'none'", "Cache-Control": "private, no-store" } });
  }
  return problem({ status: 404, code: "not_found", detail: "Unknown action." });
}

export async function POST(req: NextRequest, ctx: Ctx) {
  if (!sameOrigin(req)) return problem({ status: 403, code: "forbidden", detail: "Cross-site requests are not accepted." });
  const { action } = await ctx.params;

  if (action === "start" || action === "offline") {
    const body = (await req.json().catch(() => null)) as Record<string, unknown> | null;
    if (!body) return problem({ status: 422, code: "validation.failed", detail: "Invalid request." });
    const r = await backend<{ id: string; token?: string } & Record<string, unknown>>(action === "start" ? "/support/chat" : "/support/messages", { auth: "customer", method: "POST", body });
    if (!r.ok) return problem(r.problem);
    const res = NextResponse.json({ data: action === "start" ? { ...r.data, token: undefined } : r.data }, { status: 201, headers: NO_STORE });
    if (action === "start" && r.data.token) setChatCookie(res, r.data.id, r.data.token);
    return res;
  }

  const c = chatCredentials(req);
  if (!c) return problem({ status: 404, code: "chat.no_conversation", detail: "No active conversation." });
  const headers = { "X-Chat-Token": c.token };

  if (action === "send") {
    const after = Math.max(0, Number(req.nextUrl.searchParams.get("after") ?? 0) | 0);
    const incoming = await req.formData().catch(() => null);
    if (!incoming) return problem({ status: 422, code: "validation.failed", detail: "Invalid request." });
    const out = new FormData();
    const text = String(incoming.get("body") ?? "");
    if (text) out.set("body", text);
    for (const f of incoming.getAll("files")) if (f instanceof File && f.size > 0) out.append("files[]", f);
    const r = await backendForm<unknown>(`/support/chat/${c.id}/messages?after=${after}`, out, { auth: null, headers });
    if (!r.ok) return problem(r.problem);
    return NextResponse.json({ data: r.data }, { status: 201, headers: NO_STORE });
  }
  if (action === "end" || action === "rate") {
    const body = action === "rate" ? await req.json().catch(() => ({})) : undefined;
    const r = await backend<unknown>(`/support/chat/${c.id}/${action === "end" ? "end" : "rating"}`, { auth: null, method: "POST", body: body ?? {}, headers });
    if (!r.ok) return problem(r.problem);
    const res = NextResponse.json({ data: r.data }, { headers: NO_STORE });
    if (action === "rate") clearChatCookie(res);
    return res;
  }
  return problem({ status: 404, code: "not_found", detail: "Unknown action." });
}
