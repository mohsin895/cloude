import type { Metadata } from "next";
import { Avatar } from "@nelsis/ui";
import { requireStaff } from "@/lib/auth/session";
import { staffLogoutAction } from "../actions";
import { AdminNav } from "./AdminNav";

export const metadata: Metadata = { title: { default: "Admin", template: "%s · Admin · NELSIS CLOUD" }, robots: { index: false, follow: false } };

export default async function ConsoleLayout({ children }: { children: React.ReactNode }) {
  const me = await requireStaff();
  return (
    <div className="flex min-h-dvh bg-canvas">
      <AdminNav permissions={me.permissions} footer={
        <div className="flex items-center gap-3">
          <Avatar name={me.name} size="sm" />
          <div className="min-w-0 flex-1"><p className="type-label truncate text-ink">{me.name}</p><p className="type-body-sm truncate text-ink-muted">{me.roles.join(", ")}</p></div>
          <form action={staffLogoutAction}><button type="submit" className="type-label rounded-sm px-2 py-1 text-ink-muted hover:bg-surface-sunken hover:text-ink">Sign out</button></form>
        </div>
      } />
      <div className="flex min-w-0 flex-1 flex-col">
        <div className="flex h-14 items-center justify-between border-b border-line px-4 md:hidden">
          <span className="type-label text-ink">Admin · {me.name}</span>
          <form action={staffLogoutAction}><button type="submit" className="type-label px-2 py-1 text-ink-muted">Sign out</button></form>
        </div>
        <main id="main" className="mx-auto w-full max-w-[1360px] flex-1 px-4 py-8 md:px-8">{children}</main>
      </div>
    </div>
  );
}
