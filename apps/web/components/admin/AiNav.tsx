import Link from "next/link";

export function AiNav({ active, permissions }: { active: string; permissions: string[] }) {
  const tabs: [string, string][] = [["/admin/ai", "Copilot & insights"]];
  if (permissions.includes("ai.tools.approve")) tabs.push(["/admin/ai/approvals", "Approvals"]);
  if (permissions.includes("ai.view")) tabs.push(["/admin/ai/usage", "Usage & audit"]);
  if (permissions.includes("ai.manage")) tabs.push(["/admin/ai/config", "Configuration"]);
  return (
    <nav aria-label="AI copilot" className="-mt-2 mb-6 overflow-x-auto border-b border-line">
      <ul className="flex min-w-max gap-1">{tabs.map(([href, label]) => (
        <li key={href}><Link href={href} aria-current={active === href ? "page" : undefined} className={`type-label inline-block border-b-2 px-3 py-2 ${active === href ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{label}</Link></li>
      ))}</ul>
    </nav>
  );
}
