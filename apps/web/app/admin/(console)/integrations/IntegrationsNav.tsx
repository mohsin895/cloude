import Link from "next/link";

const TABS: [string, string][] = [["", "Overview"], ["/directory", "Provider directory"], ["/connections", "Connections"], ["/logs", "Logs"], ["/alerts", "Alerts"], ["/webhooks", "Webhooks & retry queue"], ["/developer", "Developer usage"]];

export function IntegrationsNav({ current }: { current: string }) {
  return (
    <nav aria-label="Integration center" className="mb-6 flex gap-1 overflow-x-auto border-b border-line">
      {TABS.map(([p, label]) => <Link key={p} href={`/admin/integrations${p}`} aria-current={current === p ? "page" : undefined} className={`type-label whitespace-nowrap border-b-2 px-3 py-2 ${current === p ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{label}</Link>)}
    </nav>
  );
}
