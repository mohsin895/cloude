import type { Metadata } from "next";
import { confirmStatusAction } from "../../actions";
import { ConfirmButton } from "../../ConfirmButton";

export const metadata: Metadata = { title: "Confirm status updates", robots: { index: false } };

/* Opening the link only shows a button; the subscription is confirmed by the click, so mail scanners that prefetch
   links cannot confirm (or cancel) anything on the person's behalf. */
export default async function Confirm({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params;
  return (
    <div className="mx-auto max-w-[560px] px-4 pb-24 pt-16">
      <h1 className="type-heading-lg text-ink">Confirm your subscription</h1>
      <p className="type-body-md mt-3 text-ink-muted">Press the button to receive an email when we publish or resolve a service incident or maintenance window.</p>
      <ConfirmButton label="Confirm subscription" run={confirmStatusAction.bind(null, token)} />
    </div>
  );
}
