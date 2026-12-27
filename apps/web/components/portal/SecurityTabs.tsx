import Link from "next/link";

const TABS = [["/account/security", "Password & 2FA"], ["/account/sessions", "Sessions & devices"], ["/account/activity", "Sign-in activity"]] as const;

/** The Security center groups the three account-security pages under one heading. */
export function SecurityTabs({ current }: { current: (typeof TABS)[number][0] }) {
  return (
    <nav aria-label="Security center" className="mb-8 flex gap-1 overflow-x-auto border-b border-line">
      {TABS.map(([href, label]) => (
        <Link key={href} href={href} aria-current={href === current ? "page" : undefined}
          className="type-label whitespace-nowrap px-3 py-2.5 text-ink-muted hover:text-ink aria-[current=page]:text-ink aria-[current=page]:shadow-[inset_0_-2px_0_var(--primary)]">{label}</Link>
      ))}
    </nav>
  );
}
