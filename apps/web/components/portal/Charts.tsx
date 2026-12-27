"use client";
import * as React from "react";
import { formatMinor, type Currency } from "@nelsis/ui";

/* Portal charts. One series each (no legend), design-system chart tokens, a recessive grid with one
   value axis, hover/focus tooltips, and a table view with the same numbers for screen readers and
   anyone who prefers figures. Values arrive as plain numbers; `format` says how to print them. */

type Format = { kind: "money"; currency: string } | { kind: "number"; unit: string; decimals?: number };

function fmt(v: number, f: Format, compact = false): string {
  if (f.kind === "money") {
    const cur = f.currency === "BDT" || f.currency === "USD" ? (f.currency as Currency) : null;
    if (compact) {
      const major = v / 100;
      const sym = cur === "BDT" ? "৳" : cur === "USD" ? "$" : `${f.currency} `;
      if (Math.abs(major) >= 1e7 && cur === "BDT") return `${sym}${(major / 1e7).toFixed(1)}Cr`;
      if (Math.abs(major) >= 1e5 && cur === "BDT") return `${sym}${(major / 1e5).toFixed(1)}L`;
      if (Math.abs(major) >= 1e6) return `${sym}${(major / 1e6).toFixed(1)}M`;
      if (Math.abs(major) >= 1e3) return `${sym}${(major / 1e3).toFixed(major >= 1e4 ? 0 : 1)}k`;
      return `${sym}${Math.round(major)}`;
    }
    return cur ? formatMinor(v, cur) : `${f.currency} ${(v / 100).toFixed(2)}`;
  }
  const d = f.decimals ?? (Math.abs(v) >= 100 ? 0 : 1);
  return `${v.toLocaleString("en-US", { maximumFractionDigits: d, minimumFractionDigits: 0 })}${f.unit === "%" ? "%" : f.unit ? ` ${f.unit}` : ""}`;
}

function niceMax(max: number): number {
  if (max <= 0) return 1;
  const pow = 10 ** Math.floor(Math.log10(max));
  const n = max / pow;
  return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10) * pow;
}

function useWidth<T extends HTMLElement>(): [React.RefObject<T | null>, number] {
  const ref = React.useRef<T>(null);
  const [w, setW] = React.useState(640);
  React.useLayoutEffect(() => {
    const el = ref.current;
    if (!el) return;
    const ro = new ResizeObserver(([e]) => setW(Math.max(280, Math.round(e!.contentRect.width))));
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  return [ref, w];
}

function Frame({ title, caption, children, table, empty }: { title: string; caption?: string; children: React.ReactNode; table: React.ReactNode; empty: boolean }) {
  const [asTable, setAsTable] = React.useState(false);
  return (
    <figure className="m-0 min-w-0">
      <div className="mb-3 flex items-start justify-between gap-3">
        <figcaption>
          <span className="type-label text-ink">{title}</span>
          {caption ? <span className="type-body-sm block text-ink-muted">{caption}</span> : null}
        </figcaption>
        {!empty ? (
          <button type="button" onClick={() => setAsTable((v) => !v)} aria-pressed={asTable} className="type-label rounded-sm px-2 py-1 text-ink-muted hover:bg-surface-sunken hover:text-ink">
            {asTable ? "Show chart" : "Show table"}
          </button>
        ) : null}
      </div>
      {empty ? <p className="type-body-sm rounded-md bg-surface-sunken px-4 py-8 text-center text-ink-muted">No data for this period yet.</p> : asTable ? table : children}
    </figure>
  );
}

function DataTableView({ head, rows }: { head: [string, string]; rows: [string, string][] }) {
  return (
    <div className="max-h-72 overflow-auto rounded-md border border-line">
      <table className="type-body-sm w-full">
        <thead className="sticky top-0 bg-surface-sunken"><tr><th scope="col" className="type-overline px-3 py-2 text-left text-ink-muted">{head[0]}</th><th scope="col" className="type-overline px-3 py-2 text-right text-ink-muted">{head[1]}</th></tr></thead>
        <tbody className="divide-y divide-line">{rows.map(([a, b], i) => <tr key={i}><td className="px-3 py-1.5 text-ink">{a}</td><td className="px-3 py-1.5 text-right tabular-nums text-ink">{b}</td></tr>)}</tbody>
      </table>
    </div>
  );
}

const H = 220;
const PAD = { top: 12, right: 8, bottom: 26, left: 56 };

function Grid({ w, max, f }: { w: number; max: number; f: Format }) {
  const ih = H - PAD.top - PAD.bottom;
  return (
    <g aria-hidden="true">
      {[0, 0.25, 0.5, 0.75, 1].map((r) => {
        const y = PAD.top + ih - r * ih;
        return (
          <g key={r}>
            <line x1={PAD.left} x2={w - PAD.right} y1={y} y2={y} stroke="var(--line)" strokeWidth={1} strokeDasharray={r === 0 ? undefined : "2 4"} />
            <text x={PAD.left - 8} y={y + 4} textAnchor="end" className="fill-[var(--ink-subtle)] text-[11px] tabular-nums">{fmt(max * r, f, true)}</text>
          </g>
        );
      })}
    </g>
  );
}

function Tip({ x, y, w, title, value }: { x: number; y: number; w: number; title: string; value: string }) {
  const left = Math.min(Math.max(x, 70), w - 70);
  return (
    <div role="status" className="pointer-events-none absolute z-10 -translate-x-1/2 -translate-y-full rounded-md border border-line bg-surface-raised px-3 py-2 elevation-md" style={{ left, top: y - 8 }}>
      <p className="type-body-sm whitespace-nowrap text-ink-muted">{title}</p>
      <p className="type-label whitespace-nowrap tabular-nums text-ink">{value}</p>
    </div>
  );
}

/** Vertical bars, e.g. monthly spending. */
export function BarChart({ title, caption, points, format, labelHead = "Period" }: {
  title: string; caption?: string; points: { label: string; long?: string; value: number }[]; format: Format; labelHead?: string;
}) {
  const [ref, w] = useWidth<HTMLDivElement>();
  const [hover, setHover] = React.useState<number | null>(null);
  const max = niceMax(Math.max(0, ...points.map((p) => p.value)));
  const iw = w - PAD.left - PAD.right;
  const ih = H - PAD.top - PAD.bottom;
  const band = iw / Math.max(1, points.length);
  const bw = Math.max(4, Math.min(36, band * 0.6));
  const every = Math.ceil(points.length / Math.max(1, Math.floor(iw / 56)));
  const empty = points.every((p) => p.value === 0);

  return (
    <Frame title={title} caption={caption} empty={empty} table={<DataTableView head={[labelHead, "Amount"]} rows={points.map((p) => [p.long ?? p.label, fmt(p.value, format)])} />}>
      <div ref={ref} className="relative w-full min-w-0 overflow-hidden">
        <svg width={w} height={H} role="img" aria-label={`${title}. ${points.map((p) => `${p.long ?? p.label}: ${fmt(p.value, format)}`).join("; ")}`} onMouseLeave={() => setHover(null)}>
          <Grid w={w} max={max} f={format} />
          {points.map((p, i) => {
            const cx = PAD.left + band * i + band / 2;
            const h = (p.value / max) * ih;
            const y = PAD.top + ih - h;
            const r = Math.min(4, bw / 2, h);
            const d = h <= 0 ? "" : `M${cx - bw / 2} ${PAD.top + ih}V${y + r}a${r} ${r} 0 0 1 ${r} ${-r}H${cx + bw / 2 - r}a${r} ${r} 0 0 1 ${r} ${r}V${PAD.top + ih}Z`;
            return (
              <g key={i}>
                {d ? <path d={d} fill="var(--chart-1)" opacity={hover === null || hover === i ? 1 : 0.45} /> : null}
                {i % every === 0 ? <text x={cx} y={H - 8} textAnchor="middle" className="fill-[var(--ink-subtle)] text-[11px]">{p.label}</text> : null}
                <rect x={PAD.left + band * i} y={PAD.top} width={band} height={ih} fill="transparent" tabIndex={0} aria-label={`${p.long ?? p.label}: ${fmt(p.value, format)}`}
                  onMouseEnter={() => setHover(i)} onFocus={() => setHover(i)} onBlur={() => setHover(null)} className="outline-none focus-visible:stroke-[var(--primary)]" />
              </g>
            );
          })}
        </svg>
        {hover !== null ? (
          <Tip w={w} x={PAD.left + band * hover + band / 2} y={PAD.top + ih - (points[hover]!.value / max) * ih} title={points[hover]!.long ?? points[hover]!.label} value={fmt(points[hover]!.value, format)} />
        ) : null}
      </div>
    </Frame>
  );
}

/** A line with a soft fill and a crosshair, e.g. CPU or bandwidth over time. */
export function AreaChart({ title, caption, points, format, ceiling }: {
  title: string; caption?: string; points: { label: string; long: string; value: number }[]; format: Format; ceiling?: number;
}) {
  const [ref, w] = useWidth<HTMLDivElement>();
  const [hover, setHover] = React.useState<number | null>(null);
  const max = ceiling ?? niceMax(Math.max(0, ...points.map((p) => p.value)) * 1.1);
  const iw = w - PAD.left - PAD.right;
  const ih = H - PAD.top - PAD.bottom;
  const x = (i: number) => PAD.left + (points.length <= 1 ? iw / 2 : (i / (points.length - 1)) * iw);
  const y = (v: number) => PAD.top + ih - (Math.min(v, max) / max) * ih;
  const line = points.map((p, i) => `${i ? "L" : "M"}${x(i).toFixed(1)} ${y(p.value).toFixed(1)}`).join("");
  const area = points.length ? `${line}L${x(points.length - 1).toFixed(1)} ${PAD.top + ih}L${x(0).toFixed(1)} ${PAD.top + ih}Z` : "";
  const ticks = Math.min(6, points.length);
  const tickIdx = Array.from({ length: ticks }, (_, k) => Math.round((k / Math.max(1, ticks - 1)) * (points.length - 1)));

  const onMove = (e: React.PointerEvent<SVGRectElement>) => {
    const box = e.currentTarget.getBoundingClientRect();
    const rel = (e.clientX - box.left) / box.width;
    setHover(Math.max(0, Math.min(points.length - 1, Math.round(rel * (points.length - 1)))));
  };
  const onKey = (e: React.KeyboardEvent) => {
    if (e.key === "ArrowRight") setHover((h) => Math.min(points.length - 1, (h ?? -1) + 1));
    if (e.key === "ArrowLeft") setHover((h) => Math.max(0, (h ?? points.length) - 1));
  };

  return (
    <Frame title={title} caption={caption} empty={points.length === 0} table={<DataTableView head={["Time", "Value"]} rows={points.map((p) => [p.long, fmt(p.value, format)])} />}>
      <div ref={ref} className="relative w-full min-w-0 overflow-hidden">
        <svg width={w} height={H} role="img" aria-label={`${title}: ${points.length} readings, latest ${points.length ? fmt(points[points.length - 1]!.value, format) : "none"}. Use the table view for every value.`}>
          <Grid w={w} max={max} f={format} />
          <path d={area} fill="var(--chart-1)" opacity={0.1} />
          <path d={line} fill="none" stroke="var(--chart-1)" strokeWidth={2} strokeLinejoin="round" strokeLinecap="round" />
          {tickIdx.map((i) => <text key={i} x={x(i)} y={H - 8} textAnchor={i === 0 ? "start" : i === points.length - 1 ? "end" : "middle"} className="fill-[var(--ink-subtle)] text-[11px]">{points[i]?.label}</text>)}
          {hover !== null ? (
            <g aria-hidden="true">
              <line x1={x(hover)} x2={x(hover)} y1={PAD.top} y2={PAD.top + ih} stroke="var(--line-strong)" strokeWidth={1} />
              <circle cx={x(hover)} cy={y(points[hover]!.value)} r={4} fill="var(--chart-1)" stroke="var(--surface)" strokeWidth={2} />
            </g>
          ) : null}
          <rect x={PAD.left} y={PAD.top} width={iw} height={ih} fill="transparent" tabIndex={0} aria-label={`${title}: use the left and right arrow keys to read values`}
            onPointerMove={onMove} onPointerLeave={() => setHover(null)} onKeyDown={onKey} onBlur={() => setHover(null)} className="outline-none focus-visible:stroke-[var(--primary)]" />
        </svg>
        {hover !== null ? <Tip w={w} x={x(hover)} y={y(points[hover]!.value)} title={points[hover]!.long} value={fmt(points[hover]!.value, format)} /> : null}
      </div>
    </Frame>
  );
}
