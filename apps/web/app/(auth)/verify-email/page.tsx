import type { Metadata } from "next";
import { Notice } from "@/components/auth/Notice";
import { AuthShell } from "@/components/auth/AuthShell";
import { VerifyEmailForm } from "./VerifyEmailForm";

export const metadata: Metadata = { title: "Verify your email", robots: { index: false } };

/* Verification happens on an explicit button press (a POST), never on page load, so link scanners in
   mail filters cannot confirm addresses on the user's behalf. */
export default async function VerifyEmailPage({ searchParams }: { searchParams: Promise<Record<string, string | undefined>> }) {
  const sp = await searchParams;
  const params = { id: sp.id ?? "", hash: sp.hash ?? "", expires: sp.expires ?? "", signature: sp.signature ?? "" };
  const complete = Object.values(params).every(Boolean);
  return (
    <AuthShell title="Verify your email" subtitle="Confirm that this address belongs to you.">
      {complete ? <VerifyEmailForm params={params} /> : <Notice tone="danger">This verification link is incomplete. Request a new one from your account page.</Notice>}
    </AuthShell>
  );
}
