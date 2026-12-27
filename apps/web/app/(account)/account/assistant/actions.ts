"use server";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { ActionResult, ChatReply, ProposalCard } from "@/lib/ai/types";

/* The organisation id always comes from the server-side session, never from the browser. */

export async function assistantChat(conversationId: string | null, message: string): Promise<ActionResult<ChatReply>> {
  const active = await getActiveOrg();
  if (!active) return { ok: false, code: "no_org", detail: "Choose an organisation first." };
  const r = await portal<ChatReply>(active.org.id, "ai/chat", { method: "POST", body: { message, ...(conversationId ? { conversation_id: conversationId } : {}) } });
  return r.ok ? { ok: true, data: r.data } : { ok: false, code: r.problem.code ?? "error", detail: r.problem.detail };
}

export async function assistantDecide(proposalId: string, approve: boolean): Promise<ActionResult<{ id: string; status: string; outcome?: { number?: string; ticket_id?: string } }>> {
  const active = await getActiveOrg();
  if (!active) return { ok: false, code: "no_org", detail: "Choose an organisation first." };
  if (!/^[0-9a-z]{26}$/.test(proposalId)) return { ok: false, code: "invalid", detail: "Unknown proposal." };
  const r = await portal<{ id: string; status: string; outcome?: { number?: string; ticket_id?: string } }>(active.org.id, `ai/proposals/${proposalId}/${approve ? "confirm" : "reject"}`, { method: "POST", body: {} });
  return r.ok ? { ok: true, data: r.data } : { ok: false, code: r.problem.code ?? "error", detail: r.problem.detail };
}

export type { ProposalCard };
