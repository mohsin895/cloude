import { NextResponse, type NextRequest } from "next/server";
import { backend, backendForm, backendRaw } from "@/lib/auth/backend";
import { problem, sameOrigin } from "@/lib/support/chat-server";

/* The agent console talks to this route; it forwards to the staff chat API with the agent's own session cookie. The API
   re-checks the chat.agent permission and department rules on every call, so this route only maps a fixed set of operations. */
export const dynamic = "force-dynamic";
const ID = /^[0-9a-z]{26}$/;
const NO_STORE = { "Cache-Control": "no-store" };
const POST_OPS = new Set(["claim", "messages", "transfer", "end", "ticket"]);

export async function GET(req: NextRequest, { params }: { params: Promise<{ op: string }> }) {
  const { op } = await params;
  const id = req.nextUrl.searchParams.get("id") ?? "";
  if (op === "queue") {
    const r = await backend<unknown>("/staff/chat/queue", { auth: "staff" });
    return r.ok ? NextResponse.json({ data: r.data }, { headers: NO_STORE }) : problem(r.problem);
  }
  if (op === "show" && ID.test(id)) {
    const after = Math.max(0, Number(req.nextUrl.searchParams.get("after") ?? 0) | 0);
    const r = await backend<unknown>(`/staff/chat/${id}?after=${after}`, { auth: "staff" });
    return r.ok ? NextResponse.json({ data: r.data }, { headers: NO_STORE }) : problem(r.problem);
  }
  if (op === "file" && ID.test(id) && ID.test(req.nextUrl.searchParams.get("file") ?? "")) {
    const res = await backendRaw(`/staff/chat/${id}/files/${req.nextUrl.searchParams.get("file")}`, { auth: "staff" });
    if (!res || !res.ok || !res.body) return problem({ status: res?.status === 404 ? 404 : 403, code: "attachment.unavailable", detail: "This file is not available." });
    return new NextResponse(res.body, { headers: { "Content-Type": "application/octet-stream", "Content-Disposition": res.headers.get("content-disposition") ?? "attachment", "X-Content-Type-Options": "nosniff", "Content-Security-Policy": "sandbox; default-src 'none'", "Cache-Control": "private, no-store" } });
  }
  return problem({ status: 404, code: "not_found", detail: "Unknown operation." });
}

export async function POST(req: NextRequest, { params }: { params: Promise<{ op: string }> }) {
  if (!sameOrigin(req)) return problem({ status: 403, code: "forbidden", detail: "Cross-site requests are not accepted." });
  const { op } = await params;
  if (op === "presence") {
    const body = (await req.json().catch(() => ({}))) as { status?: string };
    const r = await backend<unknown>("/staff/chat/presence", { auth: "staff", method: "POST", body: { status: body.status } });
    return r.ok ? NextResponse.json({ data: r.data }, { headers: NO_STORE }) : problem(r.problem);
  }
  const id = req.nextUrl.searchParams.get("id") ?? "";
  if (!POST_OPS.has(op) || !ID.test(id)) return problem({ status: 404, code: "not_found", detail: "Unknown operation." });
  if (op === "messages") {
    const incoming = await req.formData().catch(() => null);
    if (!incoming) return problem({ status: 422, code: "validation.failed", detail: "Invalid request." });
    const out = new FormData();
    const text = String(incoming.get("body") ?? "");
    if (text) out.set("body", text);
    for (const f of incoming.getAll("files")) if (f instanceof File && f.size > 0) out.append("files[]", f);
    const r = await backendForm<unknown>(`/staff/chat/${id}/messages`, out, { auth: "staff" });
    return r.ok ? NextResponse.json({ data: r.data }, { status: 201, headers: NO_STORE }) : problem(r.problem);
  }
  const body = (await req.json().catch(() => ({}))) as Record<string, unknown>;
  const allowed = op === "transfer" ? { staff_id: body.staff_id, department_id: body.department_id, reason: body.reason } : op === "ticket" ? { department_id: body.department_id } : {};
  const r = await backend<unknown>(`/staff/chat/${id}/${op}`, { auth: "staff", method: "POST", body: allowed });
  return r.ok ? NextResponse.json({ data: r.data }, { headers: NO_STORE }) : problem(r.problem);
}
