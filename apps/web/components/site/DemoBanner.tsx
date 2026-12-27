/** Shown on every page while the site is fed by the development demo API (meta.demo = true). */
export function DemoBanner() {
  return (
    <div role="note" className="relative z-[var(--z-sticky)] bg-warning-soft text-warning">
      <p className="mx-auto max-w-[1200px] px-4 py-2 text-center type-body-sm">
        <strong className="font-semibold">Development preview.</strong> Prices, plans and locations shown here are development demo data (mock API or the Laravel demo seed), not real offers.
      </p>
    </div>
  );
}
