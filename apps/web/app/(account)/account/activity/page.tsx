import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { SecurityTabs } from "@/components/portal/SecurityTabs";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireCustomer } from "@/lib/auth/session";
import type { LoginHistoryEntry, Paginated } from "@/lib/auth/types";

export const metadata: Metadata = { title: "Sign-in activity" };

const REASONS: Record<string, string> = {
  invalid_credentials: "Wrong password", mfa_failed: "Wrong verification code", locked_out: "Blocked: account locked",
  account_suspended: "Account suspended", account_closed: "Account closed",
};

export default async function ActivityPage({ searchParams }: { searchParams: Promise<{ page?: string }> }) {
  await requireCustomer("/account/activity");
  const page = Math.max(1, Number((await searchParams).page ?? 1) || 1);
  const r = await backend<LoginHistoryEntry[]>(`/auth/login-history?page=${page}&per_page=25`, { auth: "customer" });
  const meta = (r.ok ? r.meta : {}) as Paginated;
  const last = meta.pagination?.last_page ?? 1;

  return (
    <>
      <PageHeader title="Security center" description="Every attempt to sign in to your account, successful or not." />
      <SecurityTabs current="/account/activity" />
      <Section title="Recent attempts">
        <div className="overflow-x-auto">
          <table className="w-full text-left">
            <thead><tr className="type-overline text-ink-subtle"><th className="py-2 pr-4">Result</th><th className="py-2 pr-4">When</th><th className="py-2 pr-4">Device</th><th className="py-2">IP address</th></tr></thead>
            <tbody className="divide-y divide-line" data-testid="login-history">
              {(r.ok ? r.data : []).map((a) => (
                <tr key={a.id} className="type-body-sm">
                  <td className="py-3 pr-4">{a.succeeded ? <Badge tone="success" dot>Signed in</Badge> : <Badge tone="danger" dot>{REASONS[a.reason ?? ""] ?? "Failed"}</Badge>}</td>
                  <td className="py-3 pr-4 text-ink">{formatDateTime(a.at)}</td>
                  <td className="py-3 pr-4 text-ink-muted">{a.device}</td>
                  <td className="py-3 font-mono text-ink-muted">{a.ip}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {last > 1 ? (
          <nav className="mt-4 flex items-center gap-4" aria-label="Pages">
            {page > 1 ? <Link className="type-label text-primary" href={`?page=${page - 1}`}>← Newer</Link> : null}
            <span className="type-body-sm text-ink-muted">Page {page} of {last}</span>
            {page < last ? <Link className="type-label text-primary" href={`?page=${page + 1}`}>Older →</Link> : null}
          </nav>
        ) : null}
      </Section>
    </>
  );
}
