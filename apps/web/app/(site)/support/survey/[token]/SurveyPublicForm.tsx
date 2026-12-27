"use client";
import { Field, Textarea } from "@nelsis/ui";
import { FormAlert, SubmitButton, useAction } from "@/components/auth/FormBits";
import { submitSurveyAction } from "./actions";

export function SurveyPublicForm({ token }: { token: string }) {
  const [state, action] = useAction(submitSurveyAction);
  if (state.status === "ok") return <p role="status" className="type-body-md mt-6 text-ink">{state.message}</p>;
  return (
    <form action={action} className="mt-6 flex flex-col gap-4">
      <input type="hidden" name="token" value={token} />
      <fieldset><legend className="type-label mb-2 text-ink">Your rating</legend>
        <div className="flex flex-wrap gap-2">{[[5, "Great"], [4, "Good"], [3, "Okay"], [2, "Poor"], [1, "Bad"]].map(([n, l]) => (
          <label key={n} className="type-label inline-flex cursor-pointer items-center gap-2 rounded-md border border-line px-3 py-2 has-[:checked]:border-primary has-[:checked]:bg-primary-soft"><input type="radio" name="rating" value={n} required className="accent-primary" />{n} · {l}</label>
        ))}</div>
      </fieldset>
      <Field label="Comments (optional)"><Textarea name="comment" rows={4} maxLength={2000} /></Field>
      <FormAlert state={state} />
      <div><SubmitButton>Send feedback</SubmitButton></div>
    </form>
  );
}
