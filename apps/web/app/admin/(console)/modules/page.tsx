import type { Metadata } from "next";
import Link from "next/link";
import { Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "All modules" };

type Mod = { name: string; hint: string; href: string; permission: string | null };
const GROUPS: { title: string; modules: Mod[] }[] = [
  { title: "Customers and sales", modules: [
    { name: "Customer CRM", hint: "Companies, notes, tags, KYC, groups and 360° view", href: "/admin/crm", permission: "customers.view" },
    { name: "Enterprise accounts", hint: "Contract tier, commitment, account manager", href: "/admin/crm/enterprise", permission: "customers.view" },
    { name: "Reseller management", hint: "Tiers, customers and contract-price discounts", href: "/admin/resellers", permission: "resellers.manage" },
    { name: "Custom quotations", hint: "Build, approve, send, invoice", href: "/admin/quotations", permission: "quotes.manage" },
    { name: "Orders", hint: "Review, hold, fulfil, manual provisioning", href: "/admin/orders", permission: "orders.view" },
  ] },
  { title: "Products and pricing", modules: [
    { name: "Product management", hint: "Products, plans, options, availability", href: "/admin/catalog", permission: "catalog.view" },
    { name: "Pricing management", hint: "Prices, cycles, promotions, tax, contract prices", href: "/admin/catalog", permission: "pricing.manage" },
  ] },
  { title: "Money", modules: [
    { name: "Billing", hint: "Invoices, credit notes, recurring runs, dunning", href: "/admin/billing", permission: "billing.view" },
    { name: "Payments", hint: "Payments, bank transfers and review", href: "/admin/payments", permission: "payments.view" },
    { name: "Refunds", hint: "Requests and four-eyes approval", href: "/admin/payments", permission: "refunds.request" },
    { name: "Wallet", hint: "Balances, credits (approval above the threshold)", href: "/admin/billing/subscriptions", permission: "billing.view" },
    { name: "Subscriptions", hint: "Renewals, proration, cancellations", href: "/admin/billing/subscriptions", permission: "billing.view" },
    { name: "Revenue analytics", hint: "MRR, ARR, aging, reconciliation, exports", href: "/admin/billing", permission: "billing.view" },
  ] },
  { title: "Services and infrastructure", modules: [
    { name: "Hosting", hint: "Control panels, packages, accounts", href: "/admin/hosting", permission: "services.view" },
    { name: "VPS / VDS / GPU", hint: "Servers, profiles, GPU inventory", href: "/admin/compute", permission: "services.view" },
    { name: "Domains", hint: "Registrar, TLD prices, DNS, renewals", href: "/admin/domains", permission: "services.view" },
    { name: "Email", hint: "Mailbox providers and domains", href: "/admin/email", permission: "services.view" },
    { name: "Infrastructure providers", hint: "Provider accounts and credentials", href: "/admin/compute", permission: "providers.manage" },
    { name: "Manual provisioning", hint: "Services waiting for a person, failed jobs", href: "/admin/provisioning", permission: "services.view" },
  ] },
  { title: "Support", modules: [
    { name: "Support", hint: "Tickets, SLA, departments, canned replies", href: "/admin/support", permission: "support.view" },
    { name: "Live chat", hint: "Queue and conversations", href: "/admin/chat", permission: "chat.agent" },
    { name: "Notifications and templates", hint: "Email, SMS and in-app copy, delivery log", href: "/admin/notifications", permission: "notifications.manage" },
    { name: "AI configuration", hint: "Providers, prompts, limits, policies", href: "/admin/ai/config", permission: "ai.manage" },
  ] },
  { title: "Integrations and developers", modules: [
    { name: "Integration center", hint: "Connections, encrypted credentials, tests, health, logs, alerts", href: "/admin/integrations", permission: "integrations.view" },
    { name: "Provider directory", hint: "Eighteen categories, API versions, capabilities", href: "/admin/integrations/directory", permission: "integrations.view" },
    { name: "Webhooks and retry queue", hint: "Platform endpoints, deliveries, retries, inbound receivers", href: "/admin/integrations/webhooks", permission: "integrations.view" },
    { name: "Developer platform usage", hint: "API keys, OAuth apps, rate limits across organisations", href: "/admin/integrations/developer", permission: "developer.view" },
  ] },
  { title: "Marketing and content", modules: [
    { name: "Marketing", hint: "Campaigns and leads", href: "/admin/manage/campaigns", permission: "marketing.manage" },
    { name: "Affiliate management", hint: "Affiliates, commissions, payouts", href: "/admin/affiliates", permission: "affiliates.manage" },
    { name: "SEO", hint: "Redirects and page metadata", href: "/admin/manage/redirects", permission: "cms.manage" },
    { name: "CMS", hint: "Pages, posts, knowledge base", href: "/admin/manage/pages", permission: "cms.manage" },
  ] },
  { title: "Platform", modules: [
    { name: "Staff", hint: "Accounts, roles, sign-in controls", href: "/admin/staff", permission: "staff.manage" },
    { name: "Roles and permissions", hint: "What each role may do", href: "/admin/roles", permission: "staff.manage" },
    { name: "System settings", hint: "Site, billing policy, dashboard, approval policies", href: "/admin/system", permission: "system.settings" },
    { name: "Security center", hint: "Sign-in attempts, MFA coverage, blocks, abuse", href: "/admin/security-center", permission: "security.view" },
    { name: "Reports", hint: "Sixteen reports with CSV export", href: "/admin/reports", permission: "analytics.view" },
    { name: "Audit history", hint: "Who changed what, and when", href: "/admin/activity", permission: "audit.view" },
  ] },
];

export default async function Modules() {
  const me = await requireStaff();
  const can = (p: string | null) => p === null || me.permissions.includes(p);
  return (
    <>
      <PageHeader title="All modules" description="Every management area. Cards you cannot open are shown dimmed: ask an administrator for the permission named on the card." />
      {GROUPS.map((g) => (
        <section key={g.title} className="mb-8" aria-labelledby={`g-${g.title.replace(/\W+/g, "-")}`}>
          <h2 id={`g-${g.title.replace(/\W+/g, "-")}`} className="type-heading-sm mb-3 text-ink">{g.title}</h2>
          <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            {g.modules.map((m) => (
              <li key={m.name}>
                {can(m.permission) ? (
                  <Link href={m.href} className="flex h-full items-start gap-3 rounded-lg border border-line bg-surface p-4 hover:border-primary">
                    <Icon name="arrowRight" className="mt-0.5 size-4 shrink-0 text-primary" /><span><span className="type-label block text-ink">{m.name}</span><span className="type-body-sm block text-ink-muted">{m.hint}</span></span>
                  </Link>
                ) : (
                  <div className="flex h-full items-start gap-3 rounded-lg border border-dashed border-line bg-canvas-subtle p-4 opacity-70">
                    <Icon name="security" className="mt-0.5 size-4 shrink-0 text-ink-subtle" /><span><span className="type-label block text-ink-muted">{m.name}</span><span className="type-body-sm block text-ink-subtle">Needs “{m.permission}”</span></span>
                  </div>
                )}
              </li>
            ))}
          </ul>
        </section>
      ))}
    </>
  );
}
