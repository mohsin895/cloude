import { Icon } from "@nelsis/ui";

/** Honest fallback when the API cannot be reached: never show invented prices. */
export function ApiUnavailable({ what = "Pricing", className }: { what?: string; className?: string }) {
  return (
    <div role="status" className={`flex flex-col items-center gap-3 rounded-lg border border-dashed border-line-strong px-6 py-12 text-center ${className ?? ""}`}>
      <span className="inline-flex size-11 items-center justify-center rounded-full bg-warning-soft text-warning"><Icon name="clock" size="lg" /></span>
      <p className="type-heading-sm text-ink">{what} is temporarily unavailable</p>
      <p className="type-body-sm max-w-md text-ink-muted">We could not load live data just now. Please refresh in a minute, or <a className="text-primary underline underline-offset-4" href="/contact">contact our sales team</a> for a quote.</p>
    </div>
  );
}
