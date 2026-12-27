"use client";
import * as React from "react";
import { cn } from "../lib/cn";

/* ---------- Tabs (WAI-ARIA tabs pattern with roving focus) ---------- */

export interface TabItem {
  id: string;
  label: React.ReactNode;
  content: React.ReactNode;
  badge?: React.ReactNode;
}

export interface TabsProps {
  items: TabItem[];
  value?: string;
  defaultValue?: string;
  onValueChange?: (id: string) => void;
  variant?: "underline" | "pill";
  label: string;
  className?: string;
}

export function Tabs({ items, value, defaultValue, onValueChange, variant = "underline", label, className }: TabsProps) {
  const [inner, setInner] = React.useState(defaultValue ?? items[0]?.id);
  const current = value ?? inner;
  const base = React.useId().replace(/:/g, "");
  const refs = React.useRef<(HTMLButtonElement | null)[]>([]);
  const select = (id: string) => {
    if (value === undefined) setInner(id);
    onValueChange?.(id);
  };
  const onKey = (e: React.KeyboardEvent, i: number) => {
    const last = items.length - 1;
    const next = e.key === "ArrowRight" ? (i === last ? 0 : i + 1) : e.key === "ArrowLeft" ? (i === 0 ? last : i - 1) : e.key === "Home" ? 0 : e.key === "End" ? last : -1;
    if (next < 0) return;
    e.preventDefault();
    refs.current[next]?.focus();
    select(items[next]!.id);
  };
  return (
    <div className={className}>
      <div
        role="tablist"
        aria-label={label}
        className={cn("flex gap-1 overflow-x-auto", variant === "underline" ? "border-b border-line" : "inline-flex rounded-md bg-surface-sunken p-1")}
      >
        {items.map((t, i) => {
          const selected = t.id === current;
          return (
            <button
              key={t.id}
              ref={(el) => { refs.current[i] = el; }}
              role="tab"
              type="button"
              id={`${base}-tab-${t.id}`}
              aria-selected={selected}
              aria-controls={`${base}-panel-${t.id}`}
              tabIndex={selected ? 0 : -1}
              onClick={() => select(t.id)}
              onKeyDown={(e) => onKey(e, i)}
              className={cn(
                "type-label inline-flex items-center gap-2 whitespace-nowrap transition-colors duration-[var(--duration-fast)]",
                variant === "underline"
                  ? cn("-mb-px h-10 border-b-2 px-3", selected ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink")
                  : cn("h-8 rounded-sm px-3", selected ? "bg-surface text-ink elevation-xs" : "text-ink-muted hover:text-ink")
              )}
            >
              {t.label}
              {t.badge}
            </button>
          );
        })}
      </div>
      {items.map((t) => (
        <div key={t.id} role="tabpanel" id={`${base}-panel-${t.id}`} aria-labelledby={`${base}-tab-${t.id}`} hidden={t.id !== current} tabIndex={0} className="pt-5 focus-visible:outline-none">
          {t.id === current ? t.content : null}
        </div>
      ))}
    </div>
  );
}

/* ---------- Breadcrumbs ---------- */

export function Breadcrumbs({ items, className }: { items: { label: string; href?: string }[]; className?: string }) {
  return (
    <nav aria-label="Breadcrumb" className={className}>
      <ol className="flex flex-wrap items-center gap-1.5 type-body-sm text-ink-muted">
        {items.map((it, i) => {
          const last = i === items.length - 1;
          return (
            <li key={i} className="flex items-center gap-1.5">
              {it.href && !last ? <a href={it.href} className="hover:text-ink hover:underline underline-offset-4">{it.label}</a> : <span aria-current={last ? "page" : undefined} className={last ? "text-ink" : undefined}>{it.label}</span>}
              {!last ? <svg viewBox="0 0 16 16" className="size-3.5 text-ink-subtle" aria-hidden="true"><path d="M6 4l4 4-4 4" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" /></svg> : null}
            </li>
          );
        })}
      </ol>
    </nav>
  );
}

/* ---------- Sidebar (customer portal / admin) ---------- */

export interface NavLink {
  label: string;
  href: string;
  icon?: React.ReactNode;
  badge?: React.ReactNode;
}
export interface NavSection {
  title?: string;
  items: NavLink[];
}

export interface SidebarProps {
  sections: NavSection[];
  activeHref: string;
  header?: React.ReactNode;
  footer?: React.ReactNode;
  /** Render links with your router (e.g. Next.js Link). Defaults to <a>. */
  renderLink?: (link: NavLink, props: { className: string; "aria-current"?: "page"; children: React.ReactNode }) => React.ReactNode;
  className?: string;
}

export function Sidebar({ sections, activeHref, header, footer, renderLink, className }: SidebarProps) {
  return (
    <aside className={cn("flex h-full w-64 flex-col border-r border-line bg-canvas-subtle", className)}>
      {header ? <div className="flex min-h-16 shrink-0 items-center px-5 py-3">{header}</div> : null}
      <nav aria-label="Main" className="min-h-0 flex-1 overflow-y-auto px-3 py-2">
        {sections.map((s, si) => (
          <div key={si} className="mb-5">
            {s.title ? <p className="type-overline mb-2 px-3 text-ink-subtle">{s.title}</p> : null}
            <ul className="flex flex-col gap-0.5">
              {s.items.map((l) => {
                const active = l.href === activeHref;
                const cls = cn(
                  "group flex h-9 items-center gap-3 rounded-md px-3 type-label transition-colors duration-[var(--duration-fast)]",
                  active ? "bg-primary-soft text-primary-soft-ink" : "text-ink-muted hover:bg-surface-sunken hover:text-ink"
                );
                const children = (
                  <>
                    {l.icon ? <span className="inline-flex [&>svg]:size-[18px]" aria-hidden="true">{l.icon}</span> : null}
                    <span className="flex-1 truncate">{l.label}</span>
                    {l.badge}
                  </>
                );
                const props = { className: cls, "aria-current": active ? ("page" as const) : undefined, children };
                return <li key={l.href}>{renderLink ? renderLink(l, props) : <a href={l.href} {...props} />}</li>;
              })}
            </ul>
          </div>
        ))}
      </nav>
      {footer ? <div className="shrink-0 border-t border-line p-3">{footer}</div> : null}
    </aside>
  );
}

/* ---------- TopNav (marketing + portal header) ---------- */

export interface TopNavProps {
  brand: React.ReactNode;
  links?: { label: string; href: string }[];
  actions?: React.ReactNode;
  /** Glass header that floats over hero content. */
  floating?: boolean;
  activeHref?: string;
  className?: string;
}

export function TopNav({ brand, links = [], actions, floating, activeHref, className }: TopNavProps) {
  const [open, setOpen] = React.useState(false);
  const menuId = React.useId().replace(/:/g, "");
  return (
    <header className={cn("sticky top-0 z-[var(--z-sticky)] w-full", floating ? "px-3 pt-3" : "border-b border-line bg-canvas/85 backdrop-blur-md", className)}>
      <div className={cn("mx-auto flex h-14 max-w-[1200px] items-center gap-6 px-4", floating && "nc-glass rounded-xl elevation-md")}>
        <div className="flex shrink-0 items-center">{brand}</div>
        {links.length ? (
          <nav aria-label="Primary" className="hidden flex-1 md:block">
            <ul className="flex items-center gap-1">
              {links.map((l) => (
                <li key={l.href}>
                  <a
                    href={l.href}
                    aria-current={l.href === activeHref ? "page" : undefined}
                    className={cn("type-label rounded-sm px-3 py-2 transition-colors", l.href === activeHref ? "text-ink" : "text-ink-muted hover:text-ink")}
                  >
                    {l.label}
                  </a>
                </li>
              ))}
            </ul>
          </nav>
        ) : <div className="flex-1" />}
        <div className="hidden items-center gap-2 md:flex">{actions}</div>
        {links.length ? (
          <button
            type="button"
            className="ml-auto inline-flex size-10 items-center justify-center rounded-md text-ink md:hidden hover:bg-surface-sunken"
            aria-expanded={open}
            aria-controls={menuId}
            aria-label={open ? "Close menu" : "Open menu"}
            onClick={() => setOpen((o) => !o)}
          >
            <svg viewBox="0 0 20 20" className="size-5" aria-hidden="true">
              {open ? <path d="M5 5l10 10M15 5L5 15" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" /> : <path d="M3 6h14M3 10h14M3 14h14" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" />}
            </svg>
          </button>
        ) : null}
      </div>
      {open ? (
        <div id={menuId} className="mx-auto mt-2 max-w-[1200px] md:hidden">
          <div className="nc-glass rounded-xl p-3 elevation-lg">
            <ul className="flex flex-col">
              {links.map((l) => (
                <li key={l.href}>
                  <a href={l.href} className="type-body-md block rounded-md px-3 py-2.5 text-ink hover:bg-surface-sunken" onClick={() => setOpen(false)}>{l.label}</a>
                </li>
              ))}
            </ul>
            {actions ? <div className="mt-3 flex flex-col gap-2 border-t border-line pt-3">{actions}</div> : null}
          </div>
        </div>
      ) : null}
    </header>
  );
}

/* ---------- Pagination ---------- */

export function Pagination({ page, pageCount, onPageChange, className }: { page: number; pageCount: number; onPageChange: (p: number) => void; className?: string }) {
  const pages = React.useMemo(() => {
    const set = new Set([1, pageCount, page - 1, page, page + 1].filter((p) => p >= 1 && p <= pageCount));
    return [...set].sort((a, b) => a - b);
  }, [page, pageCount]);
  const btn = "type-label inline-flex h-8 min-w-8 items-center justify-center rounded-sm px-2 transition-colors";
  return (
    <nav aria-label="Pagination" className={cn("flex items-center gap-1", className)}>
      <button type="button" className={cn(btn, "text-ink-muted hover:bg-surface-sunken disabled:opacity-40")} disabled={page <= 1} onClick={() => onPageChange(page - 1)}>Previous</button>
      {pages.map((p, i) => (
        <React.Fragment key={p}>
          {i > 0 && p - pages[i - 1]! > 1 ? <span className="px-1 text-ink-subtle" aria-hidden="true">…</span> : null}
          <button type="button" aria-current={p === page ? "page" : undefined} aria-label={`Page ${p}`} className={cn(btn, p === page ? "bg-primary text-primary-ink" : "text-ink-muted hover:bg-surface-sunken")} onClick={() => onPageChange(p)}>{p}</button>
        </React.Fragment>
      ))}
      <button type="button" className={cn(btn, "text-ink-muted hover:bg-surface-sunken disabled:opacity-40")} disabled={page >= pageCount} onClick={() => onPageChange(page + 1)}>Next</button>
    </nav>
  );
}
