import * as React from "react";
import { cn } from "../lib/cn";
import { StatusPill, type ServiceStatus } from "./Badge";

/* ---------- Sparkline: tiny inline trend, decorative unless labelled ---------- */

export function Sparkline({ data, label, tone = "chart-1", className }: { data: number[]; label?: string; tone?: "chart-1" | "chart-2" | "chart-3" | "chart-4" | "danger" | "success"; className?: string }) {
  const w = 120, h = 36, pad = 2;
  if (data.length < 2) return null;
  const min = Math.min(...data), max = Math.max(...data);
  const span = max - min || 1;
  const pts = data.map((v, i) => [pad + (i / (data.length - 1)) * (w - pad * 2), h - pad - ((v - min) / span) * (h - pad * 2)] as const);
  const d = pts.map(([x, y], i) => `${i ? "L" : "M"}${x.toFixed(1)} ${y.toFixed(1)}`).join("");
  const first = pts[0]!, last = pts[pts.length - 1]!;
  const area = `${d}L${last[0].toFixed(1)} ${h}L${first[0].toFixed(1)} ${h}Z`;
  const stroke = `var(--${tone})`;
  return (
    <svg viewBox={`0 0 ${w} ${h}`} className={cn("h-9 w-[120px] overflow-visible", className)} role={label ? "img" : undefined} aria-label={label} aria-hidden={label ? undefined : true} preserveAspectRatio="none">
      <path d={area} fill={stroke} opacity="0.12" />
      <path d={d} fill="none" stroke={stroke} strokeWidth="1.75" strokeLinejoin="round" strokeLinecap="round" vectorEffect="non-scaling-stroke" />
      <circle cx={last[0]} cy={last[1]} r="2.5" fill={stroke} />
    </svg>
  );
}

/* ---------- StatCard (KPI) ---------- */

export interface StatCardProps {
  label: string;
  value: React.ReactNode;
  /** e.g. +12.4% — sign decides colour unless `deltaTone` is set. */
  delta?: string;
  deltaTone?: "good" | "bad" | "neutral";
  hint?: string;
  trend?: number[];
  icon?: React.ReactNode;
  className?: string;
}

export function StatCard({ label, value, delta, deltaTone, hint, trend, icon, className }: StatCardProps) {
  const tone = deltaTone ?? (delta?.trim().startsWith("-") ? "bad" : delta ? "good" : "neutral");
  return (
    <div className={cn("flex flex-col gap-3 rounded-lg border border-line bg-surface p-5 elevation-sm", className)}>
      <div className="flex items-center justify-between gap-3">
        <span className="type-label text-ink-muted">{label}</span>
        {icon ? <span className="inline-flex size-8 items-center justify-center rounded-md bg-primary-soft text-primary-soft-ink [&>svg]:size-4" aria-hidden="true">{icon}</span> : null}
      </div>
      <div className="flex items-end justify-between gap-3">
        <span className="font-display text-[28px] leading-[34px] font-semibold tracking-[-0.02em] text-ink tabular-nums">{value}</span>
        {trend ? <Sparkline data={trend} tone={tone === "bad" ? "danger" : "chart-1"} className="w-[96px]" /> : null}
      </div>
      {delta || hint ? (
            <span className="type-body-sm -mt-1 flex flex-wrap items-center gap-x-1.5 text-ink-muted">
              {delta ? (
                <span className={cn("inline-flex items-center gap-0.5 font-medium", tone === "good" && "text-success", tone === "bad" && "text-danger")}>
                  <svg viewBox="0 0 12 12" className={cn("size-3", delta.trim().startsWith("-") && "rotate-180")} aria-hidden="true"><path d="M6 2.5l3.5 4h-7z" fill="currentColor" /></svg>
                  {delta}
                </span>
              ) : null}
              {hint}
            </span>
      ) : null}
    </div>
  );
}

/* ---------- UsageMeter: quota bar with thresholds ---------- */

export function UsageMeter({ label, used, total, unit, warnAt = 0.8, dangerAt = 0.95, className }: { label: string; used: number; total: number; unit: string; warnAt?: number; dangerAt?: number; className?: string }) {
  const ratio = total > 0 ? Math.min(1, used / total) : 0;
  const tone = ratio >= dangerAt ? "bg-danger" : ratio >= warnAt ? "bg-warning" : "bg-primary";
  const fmt = (n: number) => n.toLocaleString(undefined, { maximumFractionDigits: 1 });
  return (
    <div className={cn("flex flex-col gap-2", className)}>
      <div className="flex items-baseline justify-between gap-3">
        <span className="type-label text-ink">{label}</span>
        <span className="type-mono-sm text-ink-muted">
          <span className="text-ink">{fmt(used)}</span> / {fmt(total)} {unit}
        </span>
      </div>
      <div role="meter" aria-label={label} aria-valuemin={0} aria-valuemax={total} aria-valuenow={used} aria-valuetext={`${fmt(used)} of ${fmt(total)} ${unit}`} className="h-2 overflow-hidden rounded-full bg-surface-sunken">
        <div className={cn("h-full rounded-full transition-[width] duration-[var(--duration-slow)] ease-standard", tone)} style={{ width: `${ratio * 100}%` }} />
      </div>
    </div>
  );
}

/* ---------- ResourceCard: one service (VPS, hosting, domain, mailbox) ---------- */

export interface ResourceCardProps {
  icon?: React.ReactNode;
  name: string;
  kind: string;
  status: ServiceStatus;
  meta?: { label: string; value: React.ReactNode; mono?: boolean }[];
  actions?: React.ReactNode;
  footer?: React.ReactNode;
  href?: string;
  className?: string;
}

export function ResourceCard({ icon, name, kind, status, meta = [], actions, footer, href, className }: ResourceCardProps) {
  return (
    <article className={cn("group relative flex flex-col gap-4 rounded-lg border border-line bg-surface p-5 elevation-sm transition-[box-shadow,border-color] duration-[var(--duration-base)] hover:elevation-md focus-within:elevation-md", className)}>
      <div className="flex items-start gap-3">
        {icon ? <span className="inline-flex size-10 shrink-0 items-center justify-center rounded-md border border-line bg-surface-sunken text-primary [&>svg]:size-5" aria-hidden="true">{icon}</span> : null}
        <div className="flex min-w-0 flex-1 flex-col">
          <h3 className="type-heading-sm truncate text-ink">
            {href ? <a href={href} className="after:absolute after:inset-0 after:content-[''] focus-visible:outline-none">{name}</a> : name}
          </h3>
          <span className="type-body-sm text-ink-muted">{kind}</span>
        </div>
        <StatusPill status={status} />
      </div>
      {meta.length ? (
        <dl className="grid grid-cols-2 gap-x-4 gap-y-3">
          {meta.map((m) => (
            <div key={m.label} className="flex min-w-0 flex-col gap-0.5">
              <dt className="type-overline text-ink-subtle">{m.label}</dt>
              <dd className={cn("truncate text-ink", m.mono ? "type-mono-sm" : "type-body-sm")}>{m.value}</dd>
            </div>
          ))}
        </dl>
      ) : null}
      {actions ? <div className="relative z-[1] flex flex-wrap gap-2">{actions}</div> : null}
      {footer ? <div className="relative z-[1] border-t border-line pt-3">{footer}</div> : null}
    </article>
  );
}

/* ---------- EmptyState ---------- */

export function EmptyState({ icon, title, description, action, className }: { icon?: React.ReactNode; title: string; description?: string; action?: React.ReactNode; className?: string }) {
  return (
    <div className={cn("flex flex-col items-center gap-3 rounded-lg border border-dashed border-line-strong px-6 py-12 text-center", className)}>
      {icon ? <span className="inline-flex size-12 items-center justify-center rounded-full bg-primary-soft text-primary-soft-ink [&>svg]:size-6" aria-hidden="true">{icon}</span> : null}
      <h3 className="type-heading-sm text-ink">{title}</h3>
      {description ? <p className="type-body-sm max-w-sm text-ink-muted">{description}</p> : null}
      {action ? <div className="mt-2">{action}</div> : null}
    </div>
  );
}

/* ---------- Avatar ---------- */

export function Avatar({ name, src, size = "md", className }: { name: string; src?: string; size?: "sm" | "md" | "lg"; className?: string }) {
  const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]!.toUpperCase()).join("");
  const s = { sm: "size-7 text-[11px]", md: "size-9 text-[13px]", lg: "size-12 text-[16px]" }[size];
  return src ? (
    <img src={src} alt={name} className={cn("rounded-full object-cover", s, className)} />
  ) : (
    <span role="img" aria-label={name} className={cn("inline-flex items-center justify-center rounded-full bg-primary-soft font-semibold text-primary-soft-ink", s, className)}>{initials}</span>
  );
}
