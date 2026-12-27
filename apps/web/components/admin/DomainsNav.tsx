import Link from "next/link";

const TABS = [
  ["/admin/domains", "Registrars"], ["/admin/domains/tlds", "Extensions"], ["/admin/domains/portfolio", "All domains"], ["/admin/domains/operations", "Operations"], ["/admin/domains/webhooks", "Webhooks"],
] as const;

export function DomainsNav({ active }: { active: string }) {
  return (
    <nav aria-label="Domains and DNS" className="-mt-2 mb-6 overflow-x-auto border-b border-line">
      <ul className="flex min-w-max gap-1">{TABS.map(([href, label]) => (
        <li key={href}><Link href={href} aria-current={active === href ? "page" : undefined}
          className={`type-label inline-block border-b-2 px-3 py-2 ${active === href ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{label}</Link></li>
      ))}</ul>
    </nav>
  );
}
