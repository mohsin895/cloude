import Link from "next/link";

const TABS: [string, string][] = [["", "Overview"], ["/docs", "API reference"], ["/examples", "Code examples"], ["/sandbox", "Sandbox"], ["/oauth", "OAuth apps"], ["/webhooks", "Webhooks"], ["/usage", "Usage"], ["/logs", "Request logs"]];

export function DeveloperNav({ current }: { current: string }) {
  return (
    <nav aria-label="Developer portal" className="mb-6 flex gap-1 overflow-x-auto border-b border-line">
      {TABS.map(([p, label]) => (
        <Link key={p} href={`/account/developer${p}`} aria-current={current === p ? "page" : undefined} className={`type-label whitespace-nowrap border-b-2 px-3 py-2 ${current === p ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{label}</Link>
      ))}
      <Link href="/account/api" className="type-label whitespace-nowrap border-b-2 border-transparent px-3 py-2 text-ink-muted hover:text-ink">API keys</Link>
    </nav>
  );
}
