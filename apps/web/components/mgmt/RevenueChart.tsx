import type { Dashboard } from "@/lib/mgmt/types";
import { amt } from "@/lib/mgmt/format";

/* Monthly recognised revenue and cash collected, as paired bars on one axis (same unit, so one scale).
   Colours are the first two categorical chart tokens; the legend, the values in the table view and the
   bar titles mean the colour is never the only carrier of meaning. */
export function RevenueChart({ series, currency }: { series: Dashboard["revenue"]["series"]; currency: string }) {
  const rows = series.map((m) => ({ label: m.label, revenue: Number(m.revenue) || 0, collected: Number(m.collected) || 0 }));
  const max = Math.max(1, ...rows.flatMap((r) => [r.revenue, r.collected]));
  const W = 560, H = 200, left = 8, bottom = 24, top = 8;
  const plotH = H - bottom - top;
  const slot = (W - left) / Math.max(1, rows.length);
  const bar = Math.min(26, slot / 2 - 4);
  return (
    <figure>
      <figcaption className="mb-3 flex flex-wrap items-center gap-x-5 gap-y-1">
        <span className="type-label text-ink">Revenue and collections, last {rows.length} months ({currency})</span>
        <span className="type-body-sm inline-flex items-center gap-1.5 text-ink-muted"><span className="inline-block size-2.5 rounded-sm bg-chart-1" aria-hidden="true" />Recognised revenue</span>
        <span className="type-body-sm inline-flex items-center gap-1.5 text-ink-muted"><span className="inline-block size-2.5 rounded-sm bg-chart-2" aria-hidden="true" />Collected</span>
      </figcaption>
      <svg viewBox={`0 0 ${W} ${H}`} className="h-auto w-full" role="img" aria-label={`Monthly revenue and collections in ${currency}. The values are in the table below.`}>
        <line x1={left} x2={W} y1={H - bottom} y2={H - bottom} stroke="var(--line)" />
        {rows.map((r, i) => {
          const x = left + i * slot + slot / 2;
          const h1 = (r.revenue / max) * plotH, h2 = (r.collected / max) * plotH;
          return (
            <g key={r.label}>
              <rect x={x - bar - 1} y={H - bottom - h1} width={bar} height={Math.max(h1, 0)} rx="3" fill="var(--chart-1)"><title>{`${r.label} revenue: ${amt(r.revenue, currency)}`}</title></rect>
              <rect x={x + 1} y={H - bottom - h2} width={bar} height={Math.max(h2, 0)} rx="3" fill="var(--chart-2)"><title>{`${r.label} collected: ${amt(r.collected, currency)}`}</title></rect>
              <text x={x} y={H - 7} textAnchor="middle" className="fill-ink-muted" style={{ fontSize: 11 }}>{r.label}</text>
            </g>
          );
        })}
      </svg>
      <details className="mt-2">
        <summary className="type-body-sm cursor-pointer text-ink-muted hover:text-ink">View as table</summary>
        <table className="type-body-sm mt-2 w-full">
          <thead><tr className="text-left text-ink-muted"><th className="py-1 pr-4 font-medium">Month</th><th className="py-1 pr-4 text-right font-medium">Revenue</th><th className="py-1 text-right font-medium">Collected</th></tr></thead>
          <tbody>{rows.map((r) => <tr key={r.label} className="border-t border-line"><td className="py-1 pr-4">{r.label}</td><td className="py-1 pr-4 text-right tabular-nums">{amt(r.revenue, currency)}</td><td className="py-1 text-right tabular-nums">{amt(r.collected, currency)}</td></tr>)}</tbody>
        </table>
      </details>
    </figure>
  );
}
