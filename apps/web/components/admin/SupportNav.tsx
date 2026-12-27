import Link from "next/link";

export function SupportNav({ active, canManage }: { active: string; canManage: boolean }) {
  const tabs: [string, string][] = [["/admin/support", "Queue"], ["/admin/support?spam=1", "Held as spam"], ...(canManage ? ([["/admin/support/config", "Departments, SLA & rules"]] as [string, string][]) : [])];
  return (
    <nav aria-label="Support" className="-mt-2 mb-6 overflow-x-auto border-b border-line">
      <ul className="flex min-w-max gap-1">{tabs.map(([href, label]) => (
        <li key={href}><Link href={href} aria-current={active === href ? "page" : undefined} className={`type-label inline-block border-b-2 px-3 py-2 ${active === href ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{label}</Link></li>
      ))}</ul>
    </nav>
  );
}
