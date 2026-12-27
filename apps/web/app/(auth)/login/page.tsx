import type { Metadata } from "next";
import Link from "next/link";
import { redirect } from "next/navigation";
import { Notice } from "@/components/auth/Notice";
import { AuthShell } from "@/components/auth/AuthShell";
import { getCustomer, safeNext } from "@/lib/auth/session";
import { SocialButtons } from "../SocialButtons";
import { LoginForm } from "./LoginForm";

export const metadata: Metadata = { title: "Sign in", robots: { index: false } };

const NOTICES: Record<string, { tone: "success" | "info" | "danger"; text: string }> = {
  reset: { tone: "success", text: "Your password was changed. Sign in with your new password." },
  signed_out: { tone: "info", text: "You’re signed out." },
  expired: { tone: "info", text: "Your session ended. Please sign in again." },
};

const SOCIAL_ERRORS: Record<string, string> = {
  "social.account_exists": "An account with this email already exists. Sign in with your password, then link the provider from Security settings.",
  "social.email_unverified": "That provider didn’t share a verified email address. Register with your email instead.",
  "social.state_invalid": "The sign-in link expired. Please try again.",
};

export default async function LoginPage({ searchParams }: { searchParams: Promise<Record<string, string | undefined>> }) {
  const sp = await searchParams;
  const next = safeNext(sp.next, "/account");
  if (await getCustomer()) redirect(next);
  const notice = Object.keys(NOTICES).find((k) => sp[k]);
  const socialError = sp.error ? SOCIAL_ERRORS[sp.error] ?? "Sign-in with that provider didn’t complete. Please try again." : null;

  return (
    <AuthShell title="Sign in" subtitle="Welcome back to NELSIS CLOUD." footer={<>New here? <Link href={`/register${sp.next ? `?next=${encodeURIComponent(next)}` : ""}`} className="type-label text-primary hover:underline underline-offset-4">Create an account</Link></>}>
      {notice ? <Notice tone={NOTICES[notice].tone} className="mb-4">{NOTICES[notice].text}</Notice> : null}
      {socialError ? <Notice tone="danger" className="mb-4">{socialError}</Notice> : null}
      <LoginForm next={next} />
      <SocialButtons next={next} />
    </AuthShell>
  );
}
