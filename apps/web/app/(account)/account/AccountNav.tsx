"use client";
import * as React from "react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { Drawer, Icon, Sidebar } from "@nelsis/ui";
import { BrandLogo } from "@/components/site/BrandLogo";

type Item = { label: string; href: string; icon: React.ReactNode; permission?: string };
type Group = { title?: string; items: Item[] };

/* The 22 portal sections. Items the member's role cannot open are hidden (the API refuses them anyway). */
const GROUPS: Group[] = [
  { items: [{ label: "Overview", href: "/account", icon: <Icon name="dashboard" /> }] },
  { title: "Services", items: [
    { label: "My services", href: "/account/services", icon: <Icon name="services" />, permission: "services.view" },
    { label: "Hosting", href: "/account/services/hosting", icon: <Icon name="hosting" />, permission: "services.view" },
    { label: "VPS", href: "/account/services/vps", icon: <Icon name="vps" />, permission: "services.view" },
    { label: "VDS", href: "/account/services/vds", icon: <Icon name="vds" />, permission: "services.view" },
    { label: "GPU servers", href: "/account/services/gpu", icon: <Icon name="gpu" />, permission: "services.view" },
    { label: "Dedicated servers", href: "/account/services/dedicated", icon: <Icon name="dedicated" />, permission: "services.view" },
  ] },
  { title: "Domains & email", items: [
    { label: "Domain portfolio", href: "/account/domains", icon: <Icon name="domain" />, permission: "services.view" },
    { label: "DNS management", href: "/account/dns", icon: <Icon name="cloud" />, permission: "services.view" },
    { label: "Business email", href: "/account/email", icon: <Icon name="email" />, permission: "services.view" },
    { label: "SSL certificates", href: "/account/ssl", icon: <Icon name="ssl" />, permission: "services.view" },
    { label: "Backups", href: "/account/backups", icon: <Icon name="backup" />, permission: "services.view" },
    { label: "SSH keys", href: "/account/ssh-keys", icon: <Icon name="security" />, permission: "services.view" },
  ] },
  { title: "Billing", items: [
    { label: "Billing overview", href: "/account/billing", icon: <Icon name="billing" />, permission: "billing.view" },
    { label: "Invoices", href: "/account/billing/invoices", icon: <Icon name="receipt" />, permission: "billing.view" },
    { label: "Payments", href: "/account/billing/payments", icon: <Icon name="payment" />, permission: "billing.view" },
    { label: "Wallet", href: "/account/billing/wallet", icon: <Icon name="wallet" />, permission: "billing.view" },
    { label: "Subscriptions", href: "/account/billing/subscriptions", icon: <Icon name="activity" />, permission: "billing.view" },
    { label: "Billing settings", href: "/account/billing/settings", icon: <Icon name="settings" />, permission: "billing.view" },
    { label: "Quotations", href: "/account/quotations", icon: <Icon name="document" />, permission: "billing.view" },
    { label: "Quotes", href: "/account/quotes", icon: <Icon name="document" />, permission: "billing.view" },
    { label: "Orders", href: "/account/orders", icon: <Icon name="order" />, permission: "billing.view" },
  ] },
  { title: "Help", items: [{ label: "Support", href: "/account/support", icon: <Icon name="support" />, permission: "support.view" }, { label: "AI assistant", href: "/account/assistant", icon: <Icon name="chat" />, permission: "ai.use" }] },
  { title: "Account", items: [
    { label: "Team", href: "/account/team", icon: <Icon name="team" />, permission: "members.view" },
    { label: "API keys", href: "/account/api", icon: <Icon name="apiKey" /> },
    { label: "Developer portal", href: "/account/developer", icon: <Icon name="console" />, permission: "api_tokens.manage" },
    { label: "Security center", href: "/account/security", icon: <Icon name="security" /> },
    { label: "Profile settings", href: "/account/profile", icon: <Icon name="settings" /> },
  ] },
];

const EXTRA_ACTIVE: [string, string][] = [["/account/service/", "/account/services"], ["/account/sessions", "/account/security"], ["/account/activity", "/account/security"], ["/account/organizations", "/account/team"]];

function useSections(permissions: string[]) {
  const pathname = usePathname();
  const sections = React.useMemo(() => GROUPS.map((g) => ({ ...g, items: g.items.filter((i) => !i.permission || permissions.includes(i.permission)) })).filter((g) => g.items.length), [permissions]);
  const hrefs = sections.flatMap((s) => s.items).map((i) => i.href);
  const mapped = EXTRA_ACTIVE.find(([prefix]) => pathname.startsWith(prefix))?.[1];
  const active = mapped ?? (hrefs.filter((h) => pathname === h || (h !== "/account" && pathname.startsWith(h + "/")) || pathname === h).sort((a, b) => b.length - a.length)[0] ?? "/account");
  return { sections, active, pathname };
}

const renderLink = (l: { href: string }, p: { className: string; "aria-current"?: "page"; children: React.ReactNode }) => (
  <Link href={l.href} className={p.className} aria-current={p["aria-current"]}>{p.children}</Link>
);

export function AccountNav({ footer, header, permissions }: { footer: React.ReactNode; header: React.ReactNode; permissions: string[] }) {
  const { sections, active } = useSections(permissions);
  return (
    <Sidebar
      className="sticky top-0 hidden h-dvh shrink-0 lg:flex"
      sections={sections}
      activeHref={active}
      header={<div className="flex w-full min-w-0 flex-col gap-4"><Link href="/" aria-label="NELSIS CLOUD home"><BrandLogo size="sm" /></Link>{header}</div>}
      footer={footer}
      renderLink={renderLink}
    />
  );
}

export function MobileAccountNav({ title, header, footer, permissions, bell }: { title: string; header: React.ReactNode; footer: React.ReactNode; permissions: string[]; bell: React.ReactNode }) {
  const [open, setOpen] = React.useState(false);
  const { sections, active, pathname } = useSections(permissions);
  React.useEffect(() => setOpen(false), [pathname]);
  return (
    <>
      <div className="sticky top-0 z-[var(--z-sticky)] flex h-14 items-center gap-2 border-b border-line bg-canvas/95 px-3 backdrop-blur lg:hidden">
        <button type="button" onClick={() => setOpen(true)} aria-label="Open menu" aria-expanded={open} className="inline-flex size-10 items-center justify-center rounded-md text-ink hover:bg-surface-sunken">
          <svg viewBox="0 0 24 24" className="size-5" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" /></svg>
        </button>
        <span className="type-label min-w-0 flex-1 truncate text-ink">{title}</span>
        {bell}
      </div>
      <Drawer open={open} onOpenChange={setOpen} side="left" width="sm" title="Menu">
        <div className="-mx-2 flex flex-col gap-4">
          {header}
          <nav aria-label="Portal">
            {sections.map((s, i) => (
              <div key={i} className="mb-3">
                {s.title ? <p className="type-overline px-2 pb-1 text-ink-subtle">{s.title}</p> : null}
                <ul>
                  {s.items.map((it) => (
                    <li key={it.href}>
                      <Link href={it.href} aria-current={active === it.href ? "page" : undefined}
                        className="type-label flex items-center gap-3 rounded-md px-2 py-2 text-ink-muted hover:bg-surface-sunken hover:text-ink aria-[current=page]:bg-primary-soft aria-[current=page]:text-primary-soft-ink [&>svg]:size-4">
                        {it.icon}{it.label}
                      </Link>
                    </li>
                  ))}
                </ul>
              </div>
            ))}
          </nav>
          <div className="border-t border-line pt-4">{footer}</div>
        </div>
      </Drawer>
    </>
  );
}
