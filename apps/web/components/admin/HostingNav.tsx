import Link from "next/link";

const TABS = [
  ["/admin/hosting", "Servers"], ["/admin/hosting/packages", "Packages"], ["/admin/hosting/accounts", "Accounts"],
  ["/admin/hosting/operations", "Operations"], ["/admin/hosting/activity", "Webhooks & migrations"],
] as const;

export function HostingNav({ active }: { active: string }) {
  return (
    <nav aria-label="Hosting" className="-mt-2 mb-6 overflow-x-auto border-b border-line">
      <ul className="flex min-w-max gap-1">{TABS.map(([href, label]) => (
        <li key={href}><Link href={href} aria-current={active === href ? "page" : undefined}
          className={`type-label inline-block border-b-2 px-3 py-2 ${active === href ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{label}</Link></li>
      ))}</ul>
    </nav>
  );
}
