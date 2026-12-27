import Link from "next/link";

const TABS = [{ href: "/admin/payments", label: "Payments" }, { href: "/admin/payments/events", label: "Provider notifications" }];

export function PaymentNav({ active }: { active: string }) {
  return (
    <nav aria-label="Payments" className="-mt-2 mb-6 overflow-x-auto border-b border-line">
      <ul className="flex min-w-max gap-1">
        {TABS.map((t) => (
          <li key={t.href}>
            <Link href={t.href} aria-current={active === t.href ? "page" : undefined}
              className={`type-label inline-block border-b-2 px-3 py-2 ${active === t.href ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{t.label}</Link>
          </li>
        ))}
      </ul>
    </nav>
  );
}

export const PAYMENT_TONE: Record<string, "success" | "warning" | "danger" | "neutral" | "info"> = {
  succeeded: "success", pending: "warning", initiated: "neutral", failed: "danger", cancelled: "neutral", refunded: "info", partially_refunded: "info", disputed: "danger",
};
