import * as React from "react";
import { cn } from "../lib/cn";

const spinnerSize = { sm: "size-4 border-2", md: "size-5 border-2", lg: "size-8 border-[3px]" } as const;

export interface SpinnerProps extends React.HTMLAttributes<HTMLSpanElement> {
  size?: keyof typeof spinnerSize;
  /** Announced to screen readers. Omit when a parent already says what is loading (e.g. a busy button). */
  label?: string;
}

export function Spinner({ size = "md", label, className, ...props }: SpinnerProps) {
  return (
    <span role={label ? "status" : undefined} className={cn("inline-flex", className)} {...props}>
      <span
        aria-hidden="true"
        className={cn("nc-spin inline-block rounded-full border-current border-r-transparent animate-[nc-spin_700ms_linear_infinite]", spinnerSize[size])}
      />
      {label ? <span className="sr-only">{label}</span> : null}
    </span>
  );
}

export interface SkeletonProps extends React.HTMLAttributes<HTMLDivElement> {
  shape?: "rect" | "circle" | "text";
}

/** Placeholder block. Size it with width/height classes to match the content it stands in for. */
export function Skeleton({ shape = "rect", className, ...props }: SkeletonProps) {
  return (
    <div
      aria-hidden="true"
      className={cn(
        "nc-skeleton",
        shape === "circle" && "rounded-full",
        shape === "rect" && "rounded-md",
        shape === "text" && "h-3 rounded-sm",
        className
      )}
      {...props}
    />
  );
}

export function SkeletonText({ lines = 3, className }: { lines?: number; className?: string }) {
  return (
    <div className={cn("flex flex-col gap-2", className)} aria-hidden="true">
      {Array.from({ length: lines }, (_, i) => (
        <Skeleton key={i} shape="text" className={i === lines - 1 ? "w-3/5" : "w-full"} />
      ))}
    </div>
  );
}

/** Wrap a region that is loading: announces once, hides placeholder content from assistive tech. */
export function LoadingRegion({ loading, label = "Loading", children, fallback }: { loading: boolean; label?: string; children: React.ReactNode; fallback: React.ReactNode }) {
  return (
    <div aria-busy={loading} aria-live="polite">
      {loading ? (
        <>
          <span className="sr-only">{label}</span>
          {fallback}
        </>
      ) : (
        children
      )}
    </div>
  );
}

const progressTone = { primary: "bg-primary", success: "bg-success", warning: "bg-warning", danger: "bg-danger", accent: "bg-accent" } as const;

export interface ProgressProps {
  value?: number; // 0–100; omit for indeterminate
  label: string;
  showValue?: boolean;
  tone?: keyof typeof progressTone;
  className?: string;
}

export function Progress({ value, label, showValue = false, tone = "primary", className }: ProgressProps) {
  const indeterminate = value === undefined;
  const v = Math.max(0, Math.min(100, value ?? 0));
  return (
    <div className={cn("flex flex-col gap-1.5", className)}>
      <div className="flex items-baseline justify-between gap-3">
        <span className="type-label text-ink-muted">{label}</span>
        {showValue && !indeterminate ? <span className="type-mono-sm text-ink">{Math.round(v)}%</span> : null}
      </div>
      <div
        role="progressbar"
        aria-label={label}
        aria-valuemin={0}
        aria-valuemax={100}
        aria-valuenow={indeterminate ? undefined : Math.round(v)}
        className="h-2 w-full overflow-hidden rounded-full bg-surface-sunken"
      >
        <div
          className={cn("h-full rounded-full transition-[width] duration-[var(--duration-slow)] ease-standard", progressTone[tone], indeterminate && "w-1/3 motion-safe:animate-pulse")}
          style={indeterminate ? undefined : { width: `${v}%` }}
        />
      </div>
    </div>
  );
}
