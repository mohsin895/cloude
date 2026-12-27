"use client";
import * as React from "react";
import { useActionState } from "react";
import { Button } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { quotationRespondAction } from "../portal-actions";

export function QuotationRespond({ id }: { id: string }) {
  const [state, action, pending] = useActionState(quotationRespondAction, { status: "idle" as const });
  return (
    <form action={action} className="flex flex-col gap-3">
      <input type="hidden" name="quotation" value={id} />
      {state.status !== "idle" ? <Notice tone={state.status === "ok" ? "success" : "danger"}>{state.message}</Notice> : null}
      <div className="flex gap-3">
        <Button type="submit" name="decision" value="accept" loading={pending} onClick={(e) => { if (!window.confirm("Accept this quotation? Our team will invoice it. Nothing is charged by accepting.")) e.preventDefault(); }}>Accept quotation</Button>
        <Button type="submit" name="decision" value="decline" variant="secondary" loading={pending}>Decline</Button>
      </div>
    </form>
  );
}
