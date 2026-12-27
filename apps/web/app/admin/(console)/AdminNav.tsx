"use client";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { Icon, Sidebar } from "@nelsis/ui";
import { BrandLogo } from "@/components/site/BrandLogo";

type Item = { label: string; href: string; icon: React.ComponentProps<typeof Icon>["name"]; permission: string | null };
const GROUPS: { title: string; items: Item[] }[] = [
  { title: "Business", items: [
    { label: "Overview", href: "/admin", icon: "dashboard", permission: null },
    { label: "All modules", href: "/admin/modules", icon: "services", permission: null },
    { label: "Reports", href: "/admin/reports", icon: "document", permission: "analytics.view" },
    { label: "Approvals", href: "/admin/approvals", icon: "check", permission: "approvals.view" },
  ] },
  { title: "Customers & sales", items: [
    { label: "Customers (CRM)", href: "/admin/crm", icon: "team", permission: "customers.view" },
    { label: "Enterprise accounts", href: "/admin/crm/enterprise", icon: "security", permission: "customers.view" },
    { label: "Resellers", href: "/admin/resellers", icon: "team", permission: "resellers.manage" },
    { label: "Custom quotations", href: "/admin/quotations", icon: "document", permission: "quotes.manage" },
    { label: "Quote requests", href: "/admin/catalog/quotes", icon: "document", permission: "quotes.manage" },
    { label: "Orders", href: "/admin/orders", icon: "order", permission: "orders.view" },
  ] },
  { title: "Catalog & finance", items: [
    { label: "Catalog & pricing", href: "/admin/catalog", icon: "services", permission: "catalog.view" },
    { label: "Finance", href: "/admin/billing", icon: "receipt", permission: "billing.view" },
    { label: "Payments", href: "/admin/payments", icon: "payment", permission: "payments.view" },
    { label: "Payment methods", href: "/admin/settings/payments", icon: "billing", permission: "system.settings" },
  ] },
  { title: "Infrastructure", items: [
    { label: "Provisioning queue", href: "/admin/provisioning", icon: "activity", permission: "services.view" },
    { label: "Hosting panels", href: "/admin/hosting", icon: "hosting", permission: "services.view" },
    { label: "Servers & GPUs", href: "/admin/compute", icon: "vps", permission: "services.view" },
    { label: "Domains & DNS", href: "/admin/domains", icon: "domain", permission: "services.view" },
    { label: "Business email", href: "/admin/email", icon: "email", permission: "services.view" },
  ] },
  { title: "Support", items: [
    { label: "Support tickets", href: "/admin/support", icon: "support", permission: "support.view" },
    { label: "Live chat", href: "/admin/chat", icon: "chat", permission: "chat.agent" },
    { label: "Service status", href: "/admin/status", icon: "activity", permission: "status.manage" },
    { label: "Knowledge base", href: "/admin/knowledge", icon: "book", permission: "cms.manage" },
    { label: "Notifications", href: "/admin/notifications", icon: "notifications", permission: "notifications.manage" },
    { label: "AI copilot", href: "/admin/ai", icon: "chat", permission: "ai.use" },
  ] },
  { title: "Integrations", items: [
    { label: "Integration center", href: "/admin/integrations", icon: "cloudGeneric", permission: "integrations.view" },
    { label: "Provider directory", href: "/admin/integrations/directory", icon: "services", permission: "integrations.view" },
    { label: "Webhooks & retry queue", href: "/admin/integrations/webhooks", icon: "activity", permission: "integrations.view" },
    { label: "API usage", href: "/admin/integrations/developer", icon: "apiKey", permission: "developer.view" },
  ] },
  { title: "Marketing & content", items: [
    { label: "Campaigns", href: "/admin/manage/campaigns", icon: "activity", permission: "marketing.manage" },
    { label: "Leads", href: "/admin/manage/leads", icon: "team", permission: "marketing.manage" },
    { label: "Affiliates", href: "/admin/affiliates", icon: "team", permission: "affiliates.manage" },
    { label: "Pages (CMS)", href: "/admin/manage/pages", icon: "document", permission: "cms.manage" },
    { label: "Blog posts", href: "/admin/manage/posts", icon: "book", permission: "cms.manage" },
    { label: "Redirects (SEO)", href: "/admin/manage/redirects", icon: "domain", permission: "cms.manage" },
  ] },
  { title: "Platform", items: [
    { label: "System settings", href: "/admin/system", icon: "billing", permission: "system.settings" },
    { label: "Feature flags", href: "/admin/manage/feature-flags", icon: "apiKey", permission: "system.settings" },
    { label: "Staff", href: "/admin/staff", icon: "team", permission: "staff.manage" },
    { label: "Roles & permissions", href: "/admin/roles", icon: "apiKey", permission: "staff.manage" },
    { label: "Security center", href: "/admin/security-center", icon: "security", permission: "security.view" },
    { label: "Abuse reports", href: "/admin/manage/abuse-reports", icon: "security", permission: "security.manage" },
    { label: "Activity log", href: "/admin/activity", icon: "activity", permission: "audit.view" },
    { label: "My security", href: "/admin/security", icon: "security", permission: null },
  ] },
];

export function AdminNav({ permissions, footer }: { permissions: string[]; footer: React.ReactNode }) {
  const pathname = usePathname();
  const groups = GROUPS.map((g) => ({ title: g.title, items: g.items.filter((i) => i.permission === null || permissions.includes(i.permission)) })).filter((g) => g.items.length > 0);
  const items = groups.flatMap((g) => g.items);
  const active = items.map((i) => i.href).filter((h) => pathname === h || (h !== "/admin" && pathname.startsWith(h))).sort((a, b) => b.length - a.length)[0] ?? "/admin";
  return (
    <Sidebar
      className="sticky top-0 hidden h-dvh md:flex"
      header={<span className="flex items-center gap-2"><BrandLogo size="sm" /><span className="type-overline text-ink-subtle">Admin</span></span>}
      sections={groups.map((g) => ({ title: g.title, items: g.items.map((i) => ({ label: i.label, href: i.href, icon: <Icon name={i.icon} /> })) }))}
      activeHref={active}
      footer={footer}
      renderLink={(l, p) => <Link href={l.href} className={p.className} aria-current={p["aria-current"]}>{p.children}</Link>}
    />
  );
}
