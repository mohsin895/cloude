"use client";
import Link from "next/link";
import { usePathname } from "next/navigation";

const TABS = [
  ["/admin/catalog", "Overview"], ["/admin/catalog/products", "Products & plans"], ["/admin/catalog/addons", "Add-ons"], ["/admin/catalog/attributes", "Attributes"],
  ["/admin/catalog/promotions", "Promotions"], ["/admin/catalog/pricing", "Cycles, regions & tax"], ["/admin/catalog/contract-prices", "Contract prices"], ["/admin/catalog/capacity", "Capacity"],
] as const;

export function CatalogTabs() {
  const path = usePathname();
  const active = TABS.map(([h]) => h).filter((h) => path === h || (h !== "/admin/catalog" && path.startsWith(h)) || (h === "/admin/catalog/products" && path.startsWith("/admin/catalog/plans"))).sort((a, b) => b.length - a.length)[0];
  if (path.startsWith("/admin/catalog/quotes")) return null;
  return (
    <nav aria-label="Catalog" className="mb-8 flex gap-1 overflow-x-auto border-b border-line">
      {TABS.map(([href, label]) => (
        <Link key={href} href={href} aria-current={href === active ? "page" : undefined}
          className="type-label whitespace-nowrap px-3 py-2.5 text-ink-muted hover:text-ink aria-[current=page]:text-ink aria-[current=page]:shadow-[inset_0_-2px_0_var(--primary)]">{label}</Link>
      ))}
    </nav>
  );
}
