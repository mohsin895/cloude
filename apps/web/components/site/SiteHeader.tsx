"use client";
import * as React from "react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { Drawer, Icon, ThemeToggle, buttonVariants, cn } from "@nelsis/ui";
import { BrandLogo } from "@/components/site/BrandLogo";
import { navGroups } from "@/lib/content/nav";
import { CurrencySwitch } from "./CurrencyProvider";
import { CartLink } from "./CartLink";

/* Site header with an accessible mega menu (disclosure pattern: buttons with aria-expanded,
   Esc and outside click close, focus returns to the trigger) and a drawer menu on mobile. */

const PORTAL = process.env.NEXT_PUBLIC_PORTAL_URL || "/login";

export function SiteHeader() {
  const pathname = usePathname();
  const [open, setOpen] = React.useState<string | null>(null);
  const [mobile, setMobile] = React.useState(false);
  const [scrolled, setScrolled] = React.useState(false);
  const navRef = React.useRef<HTMLDivElement>(null);
  const triggers = React.useRef<Record<string, HTMLButtonElement | null>>({});

  React.useEffect(() => { setOpen(null); setMobile(false); }, [pathname]);
  React.useEffect(() => {
    const onScroll = () => setScrolled(window.scrollY > 8);
    onScroll();
    window.addEventListener("scroll", onScroll, { passive: true });
    return () => window.removeEventListener("scroll", onScroll);
  }, []);
  React.useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => { if (e.key === "Escape") { triggers.current[open]?.focus(); setOpen(null); } };
    const onClick = (e: MouseEvent) => { if (navRef.current && !navRef.current.contains(e.target as Node)) setOpen(null); };
    document.addEventListener("keydown", onKey);
    document.addEventListener("mousedown", onClick);
    return () => { document.removeEventListener("keydown", onKey); document.removeEventListener("mousedown", onClick); };
  }, [open]);

  const active = (href: string) => pathname === href || (href !== "/" && pathname.startsWith(href + "/"));
  const groupActive = (id: string) => navGroups.find((g) => g.id === id)?.items.some((i) => active(i.href));

  return (
    <header className={cn("sticky top-0 z-[var(--z-sticky)] w-full border-b transition-colors duration-[var(--duration-base)]", scrolled ? "border-line bg-canvas/85 backdrop-blur-md" : "border-transparent bg-canvas/60 backdrop-blur-sm")}>
      <div ref={navRef} className="relative mx-auto flex h-16 max-w-[1200px] items-center gap-6 px-4">
        <Link href="/" aria-label="NELSIS CLOUD home" className="shrink-0"><BrandLogo size="sm" /></Link>
        <nav aria-label="Primary" className="hidden flex-1 lg:block">
          <ul className="flex items-center gap-1">
            {navGroups.map((g) => (
              <li key={g.id}>
                <button
                  ref={(el) => { triggers.current[g.id] = el; }}
                  type="button"
                  aria-expanded={open === g.id}
                  aria-controls={`mega-${g.id}`}
                  onClick={() => setOpen((o) => (o === g.id ? null : g.id))}
                  className={cn("type-label inline-flex h-9 items-center gap-1 rounded-sm px-3 transition-colors", open === g.id || groupActive(g.id) ? "text-ink" : "text-ink-muted hover:text-ink")}
                >
                  {g.label}
                  <Icon name="chevronDown" size="xs" className={cn("transition-transform", open === g.id && "rotate-180")} />
                </button>
              </li>
            ))}
            <li><Link href="/pricing" aria-current={active("/pricing") ? "page" : undefined} className={cn("type-label inline-flex h-9 items-center rounded-sm px-3", active("/pricing") ? "text-ink" : "text-ink-muted hover:text-ink")}>Pricing</Link></li>
          </ul>
        </nav>
        <div className="ml-auto hidden items-center gap-2 lg:flex">
          <ThemeToggle />
          <CartLink />
          {PORTAL ? <a href={PORTAL} className={buttonVariants({ variant: "ghost", size: "sm" })}>Sign in</a> : null}
          <Link href="/domains" className={buttonVariants({ size: "sm" })}>Get started</Link>
        </div>
        <CartLink className="ml-auto lg:hidden" />
        <button type="button" className="inline-flex size-10 items-center justify-center rounded-md text-ink hover:bg-surface-sunken lg:hidden" aria-label="Open menu" aria-expanded={mobile} onClick={() => setMobile(true)}>
          <Icon name="menu" size="lg" />
        </button>

        {navGroups.map((g) => (
          <div key={g.id} id={`mega-${g.id}`} hidden={open !== g.id} className="absolute inset-x-4 top-full z-[var(--z-dropdown)] mt-2 hidden lg:block">
            <div className="nc-glass nc-toast-enter rounded-xl p-3 elevation-lg">
              <ul className="grid grid-cols-3 gap-1">
                {g.items.map((it) => (
                  <li key={it.href}>
                    <Link href={it.href} aria-current={active(it.href) ? "page" : undefined} className={cn("group flex gap-3 rounded-lg p-3 transition-colors hover:bg-surface-sunken", active(it.href) && "bg-primary-soft")}>
                      <span className="inline-flex size-10 shrink-0 items-center justify-center rounded-md border border-line bg-surface text-primary group-hover:border-primary"><Icon name={it.icon} size="lg" /></span>
                      <span className="flex flex-col"><span className="type-label text-ink">{it.label}</span><span className="type-body-sm text-ink-muted">{it.blurb}</span></span>
                    </Link>
                  </li>
                ))}
              </ul>
              {g.footer ? <div className="mt-2 border-t border-line px-3 pt-3"><Link href={g.footer.href} className="type-label text-primary hover:underline underline-offset-4">{g.footer.label} →</Link></div> : null}
            </div>
          </div>
        ))}
      </div>

      <Drawer open={mobile} onOpenChange={setMobile} title="Menu" width="sm">
        <nav aria-label="Mobile" className="flex flex-col gap-6">
          {navGroups.map((g) => (
            <div key={g.id}>
              <p className="type-overline mb-2 text-ink-subtle">{g.label}</p>
              <ul className="flex flex-col">
                {g.items.map((it) => (
                  <li key={it.href}>
                    <Link href={it.href} className="flex items-center gap-3 rounded-md px-2 py-2.5 type-body-md text-ink hover:bg-surface-sunken" aria-current={active(it.href) ? "page" : undefined}>
                      <Icon name={it.icon} className="text-primary" />{it.label}
                    </Link>
                  </li>
                ))}
              </ul>
            </div>
          ))}
          <div className="flex flex-col gap-3 border-t border-line pt-5">
            <Link href="/pricing" className="type-body-md text-ink">Pricing</Link>
            <div className="flex items-center justify-between"><span className="type-label text-ink-muted">Theme</span><ThemeToggle /></div>
            <div className="flex items-center justify-between"><span className="type-label text-ink-muted">Currency</span><CurrencySwitch /></div>
            <Link href="/domains" className={buttonVariants({ fullWidth: true })}>Get started</Link>
          </div>
        </nav>
      </Drawer>
    </header>
  );
}
