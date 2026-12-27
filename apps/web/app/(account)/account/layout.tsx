import type { Metadata } from "next";
import Link from "next/link";
import { Avatar, Icon } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { backend } from "@/lib/auth/backend";
import { requireCustomer } from "@/lib/auth/session";
import { getActiveOrg } from "@/lib/portal/org";
import { logoutAction } from "../../(auth)/actions";
import { AccountNav, MobileAccountNav } from "./AccountNav";
import { OrgSwitcher } from "./OrgSwitcher";
import { ChatWidget } from "@/components/support/ChatWidget";

export const metadata: Metadata = { title: { default: "Account", template: "%s · NELSIS CLOUD" }, robots: { index: false } };

export default async function AccountLayout({ children }: { children: React.ReactNode }) {
  const me = await requireCustomer();
  const [active, notes] = await Promise.all([getActiveOrg(), backend<unknown[]>("/auth/notifications", { auth: "customer" })]);
  const unread = notes.ok ? Number(notes.meta.unread ?? 0) : 0;
  const permissions = active?.org.permissions ?? [];

  const switcher = active ? <OrgSwitcher current={active.org.id} organizations={active.all.map((o) => ({ id: o.id, name: o.name, role: o.role }))} /> : null;
  const bell = (
    <Link href="/account/notifications" className="relative inline-flex size-10 items-center justify-center rounded-md text-ink-muted hover:bg-surface-sunken hover:text-ink" aria-label={unread ? `Notifications, ${unread} unread` : "Notifications"}>
      <Icon name="notifications" className="size-5" />
      {unread ? <span className="absolute right-1.5 top-1.5 min-w-4 rounded-full bg-danger px-1 text-center text-[10px] font-semibold leading-4 text-ink-inverse" aria-hidden="true">{unread > 9 ? "9+" : unread}</span> : null}
    </Link>
  );
  const footer = (
    <div className="flex items-center gap-3">
      <Avatar name={me.name} size="sm" />
      <div className="min-w-0 flex-1">
        <p className="type-label truncate text-ink">{me.name}</p>
        <p className="type-body-sm truncate text-ink-muted">{me.email}</p>
      </div>
      <form action={logoutAction}><button type="submit" className="type-label rounded-sm px-2 py-1 text-ink-muted hover:bg-surface-sunken hover:text-ink">Sign out</button></form>
    </div>
  );

  return (
    <div className="flex min-h-dvh bg-canvas">
      <AccountNav footer={footer} header={switcher} permissions={permissions} />
      <div className="flex min-w-0 flex-1 flex-col">
        <MobileAccountNav title={active?.org.name ?? me.name} header={switcher} footer={footer} permissions={permissions} bell={bell} />
        <div className="hidden h-14 items-center justify-end gap-2 border-b border-line px-8 lg:flex">
          {active ? <span className="type-body-sm mr-auto text-ink-muted">{active.org.name}</span> : null}
          {bell}
        </div>
        <main id="main" className="mx-auto w-full max-w-[1120px] px-4 py-8 md:px-8">
          {!me.email_verified ? <Notice tone="warning" className="mb-6">Please verify your email address. We sent a link to {me.email}; you can resend it from your profile settings.</Notice> : null}
          {children}
        </main>
      </div>
      <ChatWidget />
    </div>
  );
}
