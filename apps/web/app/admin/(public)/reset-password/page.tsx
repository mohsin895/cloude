import type { Metadata } from "next";
import { AuthShell } from "@/components/auth/AuthShell";
import { Notice } from "@/components/auth/Notice";
import { ResetForm } from "@/app/(auth)/reset-password/ResetForm";
import { staffResetPasswordAction } from "../../actions";

export const metadata: Metadata = { title: "Set your password", robots: { index: false, follow: false } };

export default async function StaffResetPage({ searchParams }: { searchParams: Promise<{ token?: string; email?: string }> }) {
  const { token, email } = await searchParams;
  return (
    <AuthShell title="Set your password" subtitle="For your NELSIS CLOUD staff account.">
      {token && email ? <ResetForm token={token} email={email} action={staffResetPasswordAction} /> : <Notice tone="danger">This link is incomplete. Ask an administrator to send a new one.</Notice>}
    </AuthShell>
  );
}
