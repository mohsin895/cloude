import { cn } from "@nelsis/ui";

/** Compact one-line status message (the design system's Alert is for titled, multi-part messages). */
const tones = {
  info: "border-info/25 bg-info-soft",
  success: "border-success/25 bg-success-soft",
  warning: "border-warning/30 bg-warning-soft",
  danger: "border-danger/25 bg-danger-soft",
} as const;
const dot = { info: "bg-info", success: "bg-success", warning: "bg-warning", danger: "bg-danger" } as const;

export function Notice({ tone = "info", children, className }: { tone?: keyof typeof tones; children: React.ReactNode; className?: string }) {
  return (
    <div role={tone === "danger" || tone === "warning" ? "alert" : "status"} className={cn("type-body-sm flex items-start gap-2.5 rounded-lg border p-3 text-ink", tones[tone], className)}>
      <span className={cn("mt-1.5 size-2 shrink-0 rounded-full", dot[tone])} aria-hidden="true" />
      <div className="min-w-0">{children}</div>
    </div>
  );
}
