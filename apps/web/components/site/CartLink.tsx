"use client";
import * as React from "react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { Icon, cn } from "@nelsis/ui";

/* Header cart link with the item count. The count is fetched after the page loads, so cached
   pages stay cached; it refreshes on navigation and when something is added (nelsis:cart event). */
export function CartLink({ className }: { className?: string }) {
  const pathname = usePathname();
  const [count, setCount] = React.useState(0);
  const load = React.useCallback(() => {
    fetch("/api/cart/summary", { cache: "no-store" }).then((r) => r.json()).then((b: { count?: number }) => setCount(b.count ?? 0)).catch(() => undefined);
  }, []);
  React.useEffect(load, [load, pathname]);
  React.useEffect(() => {
    window.addEventListener("nelsis:cart", load);
    return () => window.removeEventListener("nelsis:cart", load);
  }, [load]);

  return (
    <Link href="/cart" aria-label={count ? `Cart, ${count} item${count === 1 ? "" : "s"}` : "Cart"} data-testid="cart-link"
      className={cn("relative inline-flex size-9 items-center justify-center rounded-md text-ink-muted hover:bg-surface-sunken hover:text-ink", className)}>
      <Icon name="cart" size="lg" />
      {count ? <span className="type-caption absolute -right-0.5 -top-0.5 min-w-[18px] rounded-full bg-primary px-1 text-center font-semibold leading-[18px] text-primary-ink">{count}</span> : null}
    </Link>
  );
}

/** Tell the header badge the cart changed. */
export function cartChanged() {
  window.dispatchEvent(new Event("nelsis:cart"));
}
