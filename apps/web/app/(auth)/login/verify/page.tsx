import type { Metadata } from "next";
import Link from "next/link";
import { redirect } from "next/navigation";
import { AuthShell } from "@/components/auth/AuthShell";
import { readChallenge } from "@/lib/auth/cookies";
import { safeNext } from "@/lib/auth/session";
import { VerifyForm } from "./VerifyForm";

export const metadata: Metadata = { title: "Two-factor verification", robots: { index: false } };

export default async function VerifyPage({ searchParams }: { searchParams: Promise<{ next?: string }> }) {
  const { next } = await searchParams;
  if (!(await readChallenge("customer"))) redirect("/login?expired=1");
  return (
    <AuthShell title="Two-factor verification" subtitle="Enter the code from your authenticator app to finish signing in."
      footer={<Link href="/login" className="type-label text-primary hover:underline underline-offset-4">Start over</Link>}>
      <VerifyForm next={safeNext(next, "/account")} />
    </AuthShell>
  );
}
