export type SlaState = "met" | "ok" | "at_risk" | "breached" | "paused" | "closed" | null;
export type StaffTicketRow = {
  id: string; number: string; subject: string; status: string; priority: string; channel: string; department: string | null; category: string | null;
  assignee: string | null; assigned_to: string | null; customer: string | null; customer_email: string | null; escalation_level: number; created_at: string; updated_at: string;
  sla: { first_response_due_at: string | null; resolution_due_at: string | null; first_responded_at: string | null; paused: boolean; first_response: SlaState; resolution: SlaState };
};
export type StaffTicketDetail = StaffTicketRow & {
  requester: { name: string | null; email: string | null; verified_account: boolean; user_id: string | null; organization_id: string | null };
  service_id: string | null; spam_score: number; is_spam: boolean; chat_conversation_id: string | null;
  messages: { id: string; body: string; internal: boolean; at: string; from_staff: boolean; author: string; files: { id: string; name: string; size: number; scan: string; scanner: string | null; sha256: string | null }[] }[];
  history: { event: string; at: string; customer_visible: boolean; actor: string; data: Record<string, unknown> | null }[];
  survey: { rating: number | null; comment: string | null; submitted_at: string | null } | null;
  canned: { id: string; title: string; body: string }[];
};
export type SupportConfig = {
  departments: { id: string; slug: string; name: string; email: string | null; active: boolean; sort: number; staff: { id: string; name: string; lead: boolean }[] }[];
  categories: { id: string; department_id: string; slug: string; name: string; active: boolean; sort: number }[];
  sla_policies: { id: string; name: string; priority: string; first_response_minutes: number; resolution_minutes: number }[];
  canned_responses: { id: string; department_id: string | null; title: string; body: string }[];
  spam_rules: { id: string; kind: string; pattern: string; weight: number; active: boolean }[];
  staff: { id: string; name: string }[];
};
export type SupportStats = {
  days: number; tickets: number; resolved: number; first_response_within_sla_pct: number | null; breached: number; avg_first_response_minutes: number | null;
  csat: { responses: number; average: number | null; distribution: Record<string, number> }; chat: { conversations: number; avg_rating: number | null };
};
