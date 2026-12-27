"use client";
import { Field, Textarea } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { AttachmentPicker } from "@/components/support/AttachmentPicker";
import { replyTicketAction, ticketSurveyAction } from "../../portal-actions";

export function ReplyForm({ ticketId }: { ticketId: string }) {
  const [state, action] = useAction(replyTicketAction);
  return (
    <form action={action} key={String((state.data as { at?: number } | undefined)?.at ?? state.status)} className="flex flex-col gap-3">
      <input type="hidden" name="ticket" value={ticketId} />
      <Field label="Your reply" error={state.fieldErrors?.message} required><Textarea name="message" defaultValue={(state.data as { message?: string } | undefined)?.message} rows={5} required maxLength={20000} /></Field>
      <AttachmentPicker error={state.fieldErrors?.files} />
      <FormAlert state={state} />
      <div><SubmitButton>Send reply</SubmitButton></div>
    </form>
  );
}

export function SurveyForm({ ticketId }: { ticketId: string }) {
  const [state, action] = useAction(ticketSurveyAction);
  return (
    <form action={action} className="flex flex-col gap-3" data-testid="survey-form">
      <input type="hidden" name="ticket" value={ticketId} />
      <fieldset>
        <legend className="type-label mb-2 text-ink">How well did we solve this?</legend>
        <div className="flex flex-wrap gap-2">
          {[[5, "Great"], [4, "Good"], [3, "Okay"], [2, "Poor"], [1, "Bad"]].map(([n, l]) => (
            <label key={n} className="type-label inline-flex cursor-pointer items-center gap-2 rounded-md border border-line px-3 py-2 has-[:checked]:border-primary has-[:checked]:bg-primary-soft"><input type="radio" name="rating" value={n} required className="accent-primary" />{n} · {l}</label>
          ))}
        </div>
        {state.fieldErrors?.rating ? <p className="type-body-sm text-danger">{state.fieldErrors.rating}</p> : null}
      </fieldset>
      <Field label="Anything we should know? (optional)"><Textarea name="comment" rows={3} maxLength={2000} /></Field>
      <FormAlert state={state} />
      <div><SubmitButton>Send feedback</SubmitButton></div>
    </form>
  );
}
