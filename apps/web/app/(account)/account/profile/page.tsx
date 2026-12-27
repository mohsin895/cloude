import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { formatDate } from "@/lib/auth/format";
import { requireCustomer } from "@/lib/auth/session";
import { ProfileForm, ResendVerification } from "./ProfileForms";

export const metadata: Metadata = { title: "Profile" };

export default async function AccountPage({ searchParams }: { searchParams: Promise<{ welcome?: string }> }) {
  const me = await requireCustomer();
  const { welcome } = await searchParams;
  return (
    <>
      <PageHeader title="Profile" description="Your personal details. Organisation and billing details are managed per organisation." />
      {welcome ? <Notice tone="success" className="mb-6">Welcome to NELSIS CLOUD. Turn on two-factor authentication in Security to protect your account.</Notice> : null}
      <Section title="Email address" description="Used to sign in and for security notices.">
        <div className="flex flex-wrap items-center gap-3">
          <span className="type-body-md text-ink">{me.email}</span>
          {me.email_verified ? <Badge tone="success" dot>Verified</Badge> : <Badge tone="warning" dot>Not verified</Badge>}
        </div>
        {!me.email_verified ? <div className="mt-4"><ResendVerification /></div> : null}
      </Section>
      <Section title="Details">
        <ProfileForm me={me} />
      </Section>
      <p className="type-body-sm text-ink-subtle">Account created {formatDate(me.created_at)}.</p>
    </>
  );
}
