import type { Metadata } from "next";
import Link from "next/link";
import { redirect } from "next/navigation";
import { AuthShell } from "@/components/auth/AuthShell";
import { getCustomer, safeNext } from "@/lib/auth/session";
import { SocialButtons } from "../SocialButtons";
import { RegisterForm } from "./RegisterForm";

export const metadata: Metadata = { title: "Create an account", robots: { index: false } };

export default async function RegisterPage({ searchParams }: { searchParams: Promise<{ next?: string; email?: string }> }) {
  const sp = await searchParams;
  if (await getCustomer()) redirect(safeNext(sp.next, "/account"));
  return (
    <AuthShell title="Create your account" subtitle="One account for hosting, servers, domains and email."
      footer={<>Already have an account? <Link href={`/login${sp.next ? `?next=${encodeURIComponent(sp.next)}` : ""}`} className="type-label text-primary hover:underline underline-offset-4">Sign in</Link></>}>
      <RegisterForm next={sp.next ? safeNext(sp.next, "/account") : undefined} email={sp.email} />
      <SocialButtons next={sp.next} label="Sign up with" />
    </AuthShell>
  );
}
