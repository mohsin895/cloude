export type ProposalCard = { id: string; action: string; status: string; summary: string; params: Record<string, unknown> | null; expires_at: string | null; outcome?: unknown; policy_enabled?: boolean };
export type SourceCard = { slug: string; title: string; path: string };
export type ChatReply = {
  conversation_id: string;
  message: { id: string; body: string; sources: SourceCard[] };
  proposals: ProposalCard[];
  usage: { tokens_in: number; tokens_out: number };
};
export type ActionResult<T> = { ok: true; data: T } | { ok: false; code: string; detail: string };
export type InsightResult = { id: string; kind: string; metrics: unknown; summary: string | null; narrated: boolean; note: string };
export type AiStatus = { available: boolean; reason: string | null; disclaimer?: string };
export const INSIGHT_KINDS: { value: string; label: string; permission: string; help: string }[] = [
  { value: "sales", label: "Sales and revenue", permission: "analytics.view", help: "MRR, ARR, churn rate, receivables and top accounts." },
  { value: "churn", label: "Churn risk", permission: "customers.view", help: "Organisations with rule-based risk signals." },
  { value: "tickets", label: "Support queue", permission: "support.view", help: "Open tickets, SLA breaches, oldest waiting." },
  { value: "infra_alerts", label: "Infrastructure alerts", permission: "services.view", help: "Failed operations, server events, incidents." },
  { value: "capacity", label: "Capacity", permission: "services.view", help: "Fleet size and servers near their limits." },
  { value: "security", label: "Suspicious activity", permission: "security.view", help: "Failed sign-ins, blocked IPs, abuse reports." },
  { value: "cost", label: "Cost analysis", permission: "analytics.view", help: "AI spend and allocated resources. No supplier costs exist in the system." },
];
