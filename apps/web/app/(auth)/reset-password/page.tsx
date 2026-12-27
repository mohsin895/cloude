import type { Metadata } from "next";
import Link from "next/link";
import { Notice } from "@/components/auth/Notice";
import { AuthShell } from "@/components/auth/AuthShell";
import { ResetForm } from "./ResetForm";

export const metadata: Metadata = { title: "Choose a new password", robots: { index: false } };

export default async function ResetPasswordPage({ searchParams }: { searchParams: Promise<{ token?: string; email?: string }> }) {
  const { token, email } = await searchParams;
  return (
    <AuthShell title="Choose a new password" subtitle="Signing in again will be required on all your devices."
      footer={<Link href="/login" className="type-label text-primary hover:underline underline-offset-4">Back to sign in</Link>}>
      {token && email ? <ResetForm token={token} email={email} /> : <Notice tone="danger">This reset link is incomplete. Request a new one from the <Link href="/forgot-password" className="underline">reset page</Link>.</Notice>}
    </AuthShell>
  );
}
