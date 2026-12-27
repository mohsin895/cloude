import type { Metadata } from "next";
import { backend } from "@/lib/auth/backend";
import { SurveyPublicForm } from "./SurveyPublicForm";

export const metadata: Metadata = { title: "How did we do?", robots: { index: false } };
export const dynamic = "force-dynamic";

export default async function SurveyPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params;
  const r = /^[A-Za-z0-9_-]{20,100}$/.test(token) ? await backend<{ rating: number | null; expired: boolean; ticket: string }>(`/support/survey/${token}`, { auth: null }) : null;
  return (
    <div className="mx-auto max-w-[560px] px-4 pb-24 pt-16">
      <h1 className="type-heading-lg text-ink">How did we do?</h1>
      {!r || !r.ok ? <p className="type-body-md mt-4 text-ink-muted">This feedback link is not valid.</p>
        : r.data.rating ? <p className="type-body-md mt-4 text-ink-muted">Thank you. We already have your feedback for {r.data.ticket}.</p>
        : r.data.expired ? <p className="type-body-md mt-4 text-ink-muted">This feedback link has expired.</p>
        : <><p className="type-body-md mt-3 text-ink-muted">Rate the support you received for {r.data.ticket}.</p><SurveyPublicForm token={token} /></>}
    </div>
  );
}
