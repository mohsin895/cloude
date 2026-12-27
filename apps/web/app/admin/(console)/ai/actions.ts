"use server";
import { backend } from "@/lib/auth/backend";
import type { ActionResult, ChatReply, InsightResult } from "@/lib/ai/types";

/* Staff AI calls use the staff session; the API checks ai.use and each tool's own permission on every call. */

export async function staffAiChat(conversationId: string | null, message: string, audience: "admin" | "infra"): Promise<ActionResult<ChatReply>> {
  const r = await backend<ChatReply>("/staff/ai/chat", { auth: "staff", method: "POST", body: { message, audience, ...(conversationId ? { conversation_id: conversationId } : {}) } });
  return r.ok ? { ok: true, data: r.data } : { ok: false, code: r.problem.code ?? "error", detail: r.problem.detail };
}

export async function runInsight(kind: string, narrate: boolean): Promise<ActionResult<InsightResult>> {
  if (!/^[a-z_]{3,20}$/.test(kind)) return { ok: false, code: "invalid", detail: "Unknown insight." };
  const r = await backend<InsightResult>("/staff/ai/insights", { auth: "staff", method: "POST", body: { kind, narrate } });
  return r.ok ? { ok: true, data: r.data } : { ok: false, code: r.problem.code ?? "error", detail: r.problem.detail };
}

export async function explainLog(excerpt: string): Promise<ActionResult<{ explanation: string; redactions: number; note: string }>> {
  const r = await backend<{ explanation: string; redactions: number; note: string }>("/staff/ai/explain-log", { auth: "staff", method: "POST", body: { excerpt } });
  return r.ok ? { ok: true, data: r.data } : { ok: false, code: r.problem.code ?? "error", detail: r.problem.detail };
}
