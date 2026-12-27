import type { Metadata } from "next";
import { redirect } from "next/navigation";
import { AuthShell } from "@/components/auth/AuthShell";
import { Notice } from "@/components/auth/Notice";
import { getStaff } from "@/lib/auth/session";
import { StaffLoginForm } from "./StaffLoginForm";

export const metadata: Metadata = { title: "Admin sign-in", robots: { index: false, follow: false } };

export default async function StaffLoginPage({ searchParams }: { searchParams: Promise<Record<string, string | undefined>> }) {
  if (await getStaff()) redirect("/admin");
  const sp = await searchParams;
  return (
    <AuthShell title="Admin console" subtitle="Staff sign-in. Two-factor authentication is required.">
      {sp.reset ? <Notice tone="success" className="mb-4">Password saved. Sign in with your new password.</Notice> : null}
      {sp.enrolled ? <Notice tone="success" className="mb-4">Two-factor authentication is set up. Sign in again with a code.</Notice> : null}
      {sp.expired ? <Notice className="mb-4">Your session ended. Please sign in again.</Notice> : null}
      {sp.signed_out ? <Notice className="mb-4">You’re signed out.</Notice> : null}
      <StaffLoginForm />
    </AuthShell>
  );
}
