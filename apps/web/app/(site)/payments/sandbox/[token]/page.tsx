import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { Alert } from "@nelsis/ui";
import { backend } from "@/lib/auth/backend";
import { money } from "@/lib/portal/format";
import { sandboxAction } from "@/lib/orders/actions";

export const metadata: Metadata = { title: "Test payment", robots: { index: false } };
export const dynamic = "force-dynamic";

/* Development payment sandbox: stands in for a provider's hosted payment page. The API answers 404
   unless the sandbox is enabled (local/testing), so this page cannot exist in production. */
export default async function SandboxPage({ params, searchParams }: { params: Promise<{ token: string }>; searchParams: Promise<{ error?: string }> }) {
  const { token } = await params;
  const { error } = await searchParams;
  const r = await backend<{ status: string; currency: string; amount_minor: number; order_number: string | null; reference: string | null }>(`/payments/sandbox/${encodeURIComponent(token)}`);
  if (!r.ok) notFound();
  const s = r.data;
  return (
    <div className="mx-auto max-w-md px-4 py-16">
      <div className="mb-6 rounded-lg border-2 border-dashed border-warning bg-warning-soft p-4 text-center">
        <p className="type-label text-ink">TEST PAYMENT — development only</p>
        <p className="type-body-sm text-ink-muted">No money moves. This page plays the part of a payment provider.</p>
      </div>
      <div className="rounded-xl border border-line bg-surface p-6 text-center">
        <p className="type-body-sm text-ink-muted">Order {s.order_number} · reference {s.reference}</p>
        <p className="type-display-sm my-3 tabular-nums text-ink" data-testid="sandbox-amount">{money(s.amount_minor, s.currency)}</p>
        {error ? <Alert tone="danger" title="Not completed" className="mb-4 text-left">{error}</Alert> : null}
        {s.status === "open" ? (
          <form action={sandboxAction} className="flex flex-col gap-2">
            <input type="hidden" name="token" value={token} />
            <button name="outcome" value="approve" className="type-label h-11 rounded-md bg-primary text-primary-ink hover:opacity-90">Approve payment</button>
            <button name="outcome" value="decline" className="type-label h-11 rounded-md border border-line text-ink hover:bg-surface-sunken">Decline (simulate a failed card)</button>
            <button name="outcome" value="cancel" className="type-label h-11 rounded-md text-ink-muted hover:text-ink">Cancel and go back</button>
          </form>
        ) : <p className="type-body-md text-ink">This test payment is already {s.status}.</p>}
      </div>
    </div>
  );
}
