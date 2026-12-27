"use client";
import * as React from "react";
import { useRouter } from "next/navigation";
import { Button } from "@nelsis/ui";
import { staffMutate } from "@/app/admin/(console)/catalog/actions";

/* Decision controls for one approval request. The server decides whether this person may decide (not the
   requester, holds the policy's permission); these buttons only appear when it says so. */
export function ApprovalActions({ id, canDecide, canCancel }: { id: string; canDecide: boolean; canCancel: boolean }) {
  const router = useRouter();
  const [note, setNote] = React.useState("");
  const [msg, setMsg] = React.useState<string | null>(null);
  const [pending, start] = React.useTransition();
  const run = (path: string, body?: unknown) => start(async () => {
    const r = await staffMutate("mgmt", path, "POST", body, "/admin/approvals");
    setMsg(r.status === "error" ? r.message ?? "Failed." : null);
    if (r.status === "ok") router.refresh();
  });
  if (!canDecide && !canCancel) return <span className="type-body-sm text-ink-subtle">Waiting for someone else</span>;
  return (
    <div className="flex min-w-[16rem] flex-col gap-2">
      {canDecide ? (
        <>
          <label className="sr-only" htmlFor={`note-${id}`}>Decision note</label>
          <input id={`note-${id}`} value={note} onChange={(e) => setNote(e.target.value)} placeholder="Note (required to reject)" maxLength={500} className="h-9 rounded-md border border-line bg-surface px-3 type-body-sm" />
          <div className="flex gap-2">
            <Button size="sm" loading={pending} onClick={() => { if (window.confirm("Approve this request? It runs immediately under your name.")) run(`approvals/${id}/decide`, { approve: true, note: note || null }); }}>Approve</Button>
            <Button size="sm" variant="secondary" loading={pending} onClick={() => { if (!note.trim()) { setMsg("Write a note to reject."); return; } run(`approvals/${id}/decide`, { approve: false, note }); }}>Reject</Button>
          </div>
        </>
      ) : null}
      {canCancel ? <Button size="sm" variant="ghost" loading={pending} onClick={() => run(`approvals/${id}/cancel`)}>Withdraw my request</Button> : null}
      {msg ? <span role="alert" className="type-body-sm text-danger">{msg}</span> : null}
    </div>
  );
}
