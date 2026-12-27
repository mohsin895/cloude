"use client";
import * as React from "react";
import { kbVoteAction } from "./actions";

export function HelpfulVote({ slug }: { slug: string }) {
  const [state, setState] = React.useState<{ voted?: boolean; message?: string }>({});
  const [pending, start] = React.useTransition();
  const vote = (helpful: boolean) => start(async () => {
    const r = await kbVoteAction(slug, helpful);
    setState(r.ok ? { voted: true, message: helpful ? "Glad it helped." : "Sorry about that. Contact support and we will help directly." } : { message: r.message });
  });
  return (
    <div className="mt-10 rounded-xl border border-line bg-surface p-5" data-testid="kb-vote">
      <p className="type-label text-ink">Was this article helpful?</p>
      <div className="mt-3 flex gap-2">
        <button type="button" disabled={pending} onClick={() => vote(true)} className="type-label h-9 rounded-md border border-line px-4 hover:bg-surface-sunken">Yes</button>
        <button type="button" disabled={pending} onClick={() => vote(false)} className="type-label h-9 rounded-md border border-line px-4 hover:bg-surface-sunken">No</button>
      </div>
      {state.message ? <p role="status" className="type-body-sm mt-3 text-ink-muted">{state.message}</p> : null}
    </div>
  );
}
