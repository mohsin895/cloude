import type { Metadata } from "next";
import { unsubscribeStatusAction } from "../../actions";
import { ConfirmButton } from "../../ConfirmButton";

export const metadata: Metadata = { title: "Unsubscribe from status updates", robots: { index: false } };

export default async function Unsubscribe({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params;
  return (
    <div className="mx-auto max-w-[560px] px-4 pb-24 pt-16">
      <h1 className="type-heading-lg text-ink">Unsubscribe from status updates</h1>
      <p className="type-body-md mt-3 text-ink-muted">Press the button to stop all status emails to this address.</p>
      <ConfirmButton label="Unsubscribe" run={unsubscribeStatusAction.bind(null, token)} />
    </div>
  );
}
