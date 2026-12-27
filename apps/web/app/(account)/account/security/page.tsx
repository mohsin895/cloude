import type { Metadata } from "next";
import { Badge } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { SecurityTabs } from "@/components/portal/SecurityTabs";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireCustomer } from "@/lib/auth/session";
import type { MfaStatus, NotificationEntry, SocialAccounts } from "@/lib/auth/types";
import { markNotificationsReadAction } from "../actions";
import { MfaManager, PasswordForm, SocialManager } from "./SecurityForms";

export const metadata: Metadata = { title: "Security" };

export default async function SecurityPage({ searchParams }: { searchParams: Promise<{ linked?: string; social_error?: string }> }) {
  await requireCustomer("/account/security");
  const sp = await searchParams;
  const [mfa, social, notes] = await Promise.all([
    backend<MfaStatus>("/auth/mfa", { auth: "customer" }),
    backend<SocialAccounts>("/auth/social-accounts", { auth: "customer" }),
    backend<NotificationEntry[]>("/auth/notifications", { auth: "customer" }),
  ]);
  const unread = notes.ok ? Number(notes.meta.unread ?? 0) : 0;

  return (
    <>
      <PageHeader title="Security center" description="Password, two-factor authentication, sign-in methods and security alerts." />
      <SecurityTabs current="/account/security" />
      {sp.linked ? <Notice tone="success" className="mb-6">The provider is now linked to your account.</Notice> : null}
      {sp.social_error ? <Notice tone="danger" className="mb-6">{sp.social_error === "social.already_linked" ? "That account is already linked to a different NELSIS CLOUD account." : "Linking didn’t complete. Please try again."}</Notice> : null}

      <Section title="Two-factor authentication" description="A one-time code from an authenticator app, in addition to your password.">
        {mfa.ok ? <MfaManager status={mfa.data} /> : <Notice tone="danger">{mfa.problem.detail}</Notice>}
      </Section>

      <Section title={social.ok && !social.data.has_password ? "Add a password" : "Password"}>
        <PasswordForm hasPassword={social.ok ? social.data.has_password : true} />
      </Section>

      <Section title="Sign-in methods" description="Providers you can use to sign in. We never link an account automatically.">
        {social.ok ? <SocialManager accounts={social.data} /> : null}
      </Section>

      <Section title="Security alerts" description="We also email you about each of these."
        action={unread > 0 ? <form action={markNotificationsReadAction}><button className="type-label text-primary hover:underline" type="submit">Mark all as read</button></form> : null}>
        {notes.ok && notes.data.length > 0 ? (
          <ul className="divide-y divide-line">
            {notes.data.slice(0, 15).map((n) => (
              <li key={n.id} className="flex items-center justify-between gap-3 py-3">
                <span className="type-body-sm text-ink">{n.title}{!n.read ? <Badge tone="primary" className="ml-2">New</Badge> : null}</span>
                <span className="type-body-sm shrink-0 text-ink-muted">{formatDateTime(n.at)}</span>
              </li>
            ))}
          </ul>
        ) : <p className="type-body-sm text-ink-muted">No security alerts yet.</p>}
      </Section>
    </>
  );
}
