import type { Metadata } from "next";
import Link from "next/link";
import { buttonVariants } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { AuthShell } from "@/components/auth/AuthShell";
import { backend } from "@/lib/auth/backend";
import { getCustomer } from "@/lib/auth/session";
import type { InvitationPreview } from "@/lib/auth/types";
import { AcceptForm } from "./AcceptForm";

export const metadata: Metadata = { title: "Team invitation", robots: { index: false } };

const ROLE_LABEL = { owner: "Owner", admin: "Administrator", billing: "Billing", technical: "Technical" } as const;

export default async function InvitePage({ searchParams }: { searchParams: Promise<{ token?: string }> }) {
  const { token = "" } = await searchParams;
  const r = token.length === 48 ? await backend<InvitationPreview>("/invitations/preview", { body: { token } }) : null;
  if (!r || !r.ok) {
    return <AuthShell title="Invitation not found"><Notice tone="danger">This invitation link isn’t valid. Ask the person who invited you to send a new one.</Notice></AuthShell>;
  }
  const inv = r.data;
  const me = await getCustomer();
  const here = `/invite?token=${token}`;

  return (
    <AuthShell title={`Join ${inv.organization}`} subtitle={<>{inv.invited_by ?? "A team member"} invited <strong className="text-ink">{inv.email_hint}</strong> to join as <strong className="text-ink">{ROLE_LABEL[inv.role]}</strong>.</>}>
      {inv.state !== "open" ? (
        <Notice tone="warning">This invitation has {inv.state === "accepted" ? "already been accepted" : inv.state === "revoked" ? "been withdrawn" : "expired"}. Ask for a new one if you still need access.</Notice>
      ) : me ? (
        <div className="flex flex-col gap-4">
          <p className="type-body-sm text-ink-muted">You’re signed in as <span className="text-ink">{me.email}</span>. The invitation can only be accepted by the address it was sent to.</p>
          <AcceptForm token={token} organization={inv.organization} />
        </div>
      ) : (
        <div className="flex flex-col gap-3">
          <Link className={buttonVariants({ fullWidth: true })} href={`/login?next=${encodeURIComponent(here)}`}>{inv.account_exists ? "Sign in to accept" : "I already have an account"}</Link>
          {!inv.account_exists ? <Link className={buttonVariants({ variant: "secondary", fullWidth: true })} href={`/register?next=${encodeURIComponent(here)}`}>Create an account</Link> : null}
        </div>
      )}
    </AuthShell>
  );
}
