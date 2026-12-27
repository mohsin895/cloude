export type Pagination = { page: number; per_page: number; total: number; last_page: number };

type Month = { month: string; label: string; revenue: string; collected: string };
type Count = Record<string, number>;

export type Dashboard = {
  generated_at: string; period_days: number; reporting_currency: string;
  customers: { total: number; by_status: Count; new_in_period: number; with_live_service: number; users: number; pending_kyc: number };
  subscriptions: { active: number; by_status: Count; new_in_period: number };
  mrr: { by_currency: Record<string, string>; reporting: string };
  arr: { reporting: string };
  revenue: { this_month: { revenue_reporting: string; collected_reporting: string } | null; last_month: { revenue_reporting: string; collected_reporting: string } | null; series: Month[] };
  outstanding: { by_currency: Record<string, { count: number; open: string; overdue_count: number }>; reporting: string; count: number; overdue_count: number; aging: Record<string, unknown>; unconverted: string[] };
  payments: { by_status: Count; succeeded: number; failed: number; pending: number; success_rate_percent: string | null; decided: number };
  failed_orders: { in_period: number; open_now: number; placed_in_period: number; recent: { id: string; number: string; total: string; currency: string; updated_at: string; organization: string }[] };
  provisioning: { failures_in_period: number; dead_now: number; awaiting_manual: number; total_jobs_in_period: number; recent: { id: string; action: string; status: string; error: string | null; updated_at: string; label: string; organization: string }[] };
  utilization: {
    warn_percent: number; servers_reporting: number; servers_active: number; avg_cpu_percent: number | null; avg_memory_percent: number | null;
    hot_servers: { id: string; hostname: string; cpu_percent: number; memory_percent: number | null }[];
    hosting_servers: { id: string; name: string; accounts: number; max_accounts: number; percent: number | null }[]; hosting_over_warn: number;
    capacity_pools: { id: string; label: string; resource: string; percent: number }[]; pools_over_warn: number;
  };
  domain_renewals: { window_days: number; upcoming: number; upcoming_without_auto_renew: number; expired: number; total: number; next: { id: string; fqdn: string; expires_at: string; auto_renew: boolean }[] };
  support: { opened: number; resolved: number; backlog: number; median_first_response_hours: number | null; first_response_sla_breached: number; first_response_sla_rate_percent: string | null; csat_average: number | null; csat_responses: number };
  churn: { window_days: number; active_at_start: number; cancelled: number; cancelled_total_in_window: number; rate_percent: string | null; cancelled_amount_by_currency: Record<string, string>; note: string };
  products: { rows: { id: string; name: string; kind: string; live_services: number; mrr_by_currency: Record<string, string>; sold_in_period: number }[]; note: string };
  marketing: {
    leads: { total: number; by_status: Count; won: number; win_rate_percent: string | null }; attributed_customers: number; converted_customers: number; conversion_rate_percent: string | null;
    newsletter_signups: number; affiliate_referrals: number; campaigns: { campaign: string; source: string | null; touches: number; organizations: number }[]; note: string;
  };
  unconverted_currencies: string[];
};

export type ResourceSchema = {
  label: string; columns: { key: string; label: string; type?: string }[]; fields: import("@/components/admin/EntityForm").FieldDef[]; readonly: { key: string; label: string }[];
  filters: Record<string, string[] | null>; sort: string[]; default_sort: string; can_create: boolean; can_edit: boolean; can_delete: boolean; can_export: boolean;
};
