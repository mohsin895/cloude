import type { Metadata } from "next";
import { redirect } from "next/navigation";
import { AuthShell } from "@/components/auth/AuthShell";
import { readChallenge } from "@/lib/auth/cookies";
import { StaffVerifyForm } from "./StaffVerifyForm";

export const metadata: Metadata = { title: "Admin verification", robots: { index: false, follow: false } };

export default async function StaffVerifyPage() {
  if (!(await readChallenge("staff"))) redirect("/admin/login?expired=1");
  return (
    <AuthShell title="Two-factor verification" subtitle="Enter the code from your authenticator app.">
      <StaffVerifyForm />
    </AuthShell>
  );
}
