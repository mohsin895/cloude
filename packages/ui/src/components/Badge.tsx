import * as React from "react";
import { cva, type VariantProps } from "class-variance-authority";
import { cn } from "../lib/cn";

export const badgeVariants = cva("inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 h-6 text-[12px] leading-none font-medium", {
  variants: {
    tone: {
      neutral: "bg-surface-sunken text-ink-muted border border-line",
      primary: "bg-primary-soft text-primary-soft-ink",
      success: "bg-success-soft text-success",
      warning: "bg-warning-soft text-warning",
      danger: "bg-danger-soft text-danger",
      info: "bg-info-soft text-info",
      outline: "border border-line-strong text-ink-muted",
    },
  },
  defaultVariants: { tone: "neutral" },
});

export interface BadgeProps extends React.HTMLAttributes<HTMLSpanElement>, VariantProps<typeof badgeVariants> {
  dot?: boolean;
}

export function Badge({ tone, dot, className, children, ...props }: BadgeProps) {
  return (
    <span className={cn(badgeVariants({ tone }), className)} {...props}>
      {dot ? <span className="size-1.5 rounded-full bg-current" aria-hidden="true" /> : null}
      {children}
    </span>
  );
}

/** Lifecycle states from the Phase 00 architecture (orders, services, invoices, domains). */
export type ServiceStatus =
  | "active" | "pending" | "provisioning" | "suspended" | "terminated" | "failed" | "cancelled"
  | "paid" | "unpaid" | "overdue" | "refunded" | "expiring" | "expired";

const statusMap: Record<ServiceStatus, { tone: NonNullable<BadgeProps["tone"]>; label: string; live?: boolean }> = {
  active: { tone: "success", label: "Active", live: true },
  pending: { tone: "warning", label: "Pending" },
  provisioning: { tone: "info", label: "Provisioning", live: true },
  suspended: { tone: "danger", label: "Suspended" },
  terminated: { tone: "neutral", label: "Terminated" },
  failed: { tone: "danger", label: "Failed" },
  cancelled: { tone: "neutral", label: "Cancelled" },
  paid: { tone: "success", label: "Paid" },
  unpaid: { tone: "warning", label: "Unpaid" },
  overdue: { tone: "danger", label: "Overdue" },
  refunded: { tone: "neutral", label: "Refunded" },
  expiring: { tone: "warning", label: "Expiring soon" },
  expired: { tone: "danger", label: "Expired" },
};

/** Status is always text + colour, never colour alone. Live states pulse (paused under reduced motion). */
export function StatusPill({ status, className }: { status: ServiceStatus; className?: string }) {
  const s = statusMap[status];
  return (
    <span className={cn(badgeVariants({ tone: s.tone }), className)}>
      <span
        aria-hidden="true"
        className={cn("size-1.5 rounded-full bg-current", s.live && "nc-live-dot animate-[nc-pulse-dot_2s_ease-in-out_infinite]")}
      />
      {s.label}
    </span>
  );
}
