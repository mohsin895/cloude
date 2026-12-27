import Link from "next/link";

/* Tabs across the finance console. Each tab is shown only with the permission its page needs. */
const TABS: { href: string; label: string; permission: string }[] = [
  { href: "/admin/billing", label: "Overview", permission: "billing.view" },
  { href: "/admin/billing/invoices", label: "Invoices", permission: "billing.view" },
  { href: "/admin/billing/subscriptions", label: "Subscriptions", permission: "billing.view" },
  { href: "/admin/billing/usage", label: "Usage & metered prices", permission: "billing.view" },
  { href: "/admin/billing/recurring", label: "Recurring invoices", permission: "billing.view" },
  { href: "/admin/billing/reconciliation", label: "Reconciliation", permission: "payments.view" },
  { href: "/admin/billing/exports", label: "Exports", permission: "billing.export" },
  { href: "/admin/billing/settings", label: "Policy, rates & currencies", permission: "billing.view" },
  { href: "/admin/billing/runs", label: "Billing runs", permission: "billing.view" },
];

export function FinanceNav({ active, permissions }: { active: string; permissions: string[] }) {
  return (
    <nav aria-label="Finance" className="-mt-2 mb-6 overflow-x-auto border-b border-line">
      <ul className="flex min-w-max gap-1">
        {TABS.filter((t) => permissions.includes(t.permission)).map((t) => (
          <li key={t.href}>
            <Link href={t.href} aria-current={active === t.href ? "page" : undefined}
              className={`type-label inline-block border-b-2 px-3 py-2 ${active === t.href ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{t.label}</Link>
          </li>
        ))}
      </ul>
    </nav>
  );
}
