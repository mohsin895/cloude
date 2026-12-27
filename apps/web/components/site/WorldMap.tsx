import world from "@/lib/geo/world-dots.json";
import type { Location } from "@/lib/api/types";

/* Global infrastructure map. Land is a static dot grid (Natural Earth 110m, generated at build
   time); markers are API locations projected with the same equirectangular math. The visual is
   decorative; the list beside it carries the same information for screen readers. */

const { width: W, height: H, latTop, latBottom, dots } = world as unknown as { width: number; height: number; latTop: number; latBottom: number; dots: [number, number][] };
export const project = (lat: number, lon: number) => ({ x: ((lon + 180) / 360) * W, y: ((latTop - lat) / (latTop - latBottom)) * H });

// All land dots in one path: far fewer DOM nodes than one <circle> each.
const landPath = dots.map(([x, y]) => `M${x - 1.6} ${y}a1.6 1.6 0 1 0 3.2 0a1.6 1.6 0 1 0-3.2 0`).join("");

/** Put a label under its dot when another label above would collide with it. */
function placeLabels(locations: Location[]) {
  const placed: { x: number; y: number; w: number }[] = [];
  return [...locations].sort((a, b) => project(b.lat, b.lon).y - project(a.lat, a.lon).y).map((l) => {
    const { x, y } = project(l.lat, l.lon);
    const w = l.city.length * 7.5 + 10;
    const clash = placed.some((p) => Math.abs(p.x - x) < (p.w + w) / 2 && Math.abs(p.y - (y - 12)) < 18);
    const below = clash;
    placed.push({ x, y: below ? y + 24 : y - 12, w });
    return { l, below };
  });
}

export function WorldMap({ locations, className, highlight }: { locations: Location[]; className?: string; highlight?: string }) {
  const live = locations.filter((l) => l.status === "live");
  const hub = live[0];
  return (
    <svg viewBox={`0 0 ${W} ${H}`} className={className} aria-hidden="true" focusable="false">
      <path d={landPath} fill="var(--line-strong)" opacity="0.55" />
      {hub
        ? live.slice(1).map((l) => {
            const a = project(hub.lat, hub.lon), b = project(l.lat, l.lon);
            const mx = (a.x + b.x) / 2, my = Math.min(a.y, b.y) - Math.abs(a.x - b.x) * 0.18;
            return <path key={l.code} d={`M${a.x} ${a.y} Q${mx} ${my} ${b.x} ${b.y}`} fill="none" stroke="var(--accent)" strokeWidth="1.2" strokeDasharray="3 5" opacity="0.55" />;
          })
        : null}
      {placeLabels(locations).map(({ l, below }) => {
        const { x, y } = project(l.lat, l.lon);
        const on = l.status === "live";
        const hl = highlight === l.code;
        return (
          <g key={l.code} transform={`translate(${x} ${y})`}>
            {on ? <circle r={hl ? 16 : 11} fill="var(--accent)" opacity="0.18" className="nc-live-dot motion-safe:animate-[nc-pulse-dot_3s_ease-in-out_infinite]" /> : null}
            <circle r={hl ? 6.5 : 5} fill={on ? "var(--accent)" : "var(--surface-raised)"} stroke={on ? "var(--surface)" : "var(--ink-subtle)"} strokeWidth="2" strokeDasharray={on ? undefined : "2 2"} />
            <text y={below ? 24 : -12} textAnchor="middle" fontSize="13" fontFamily="var(--font-sans-stack)" fontWeight="600" fill="var(--ink)" paintOrder="stroke" stroke="var(--canvas)" strokeWidth="4">{l.city}</text>
          </g>
        );
      })}
    </svg>
  );
}

export function LocationList({ locations, categoryNames }: { locations: Location[]; categoryNames: Record<string, string> }) {
  return (
    <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
      {locations.map((l) => (
        <li key={l.code} className="flex flex-col gap-2 rounded-lg border border-line bg-surface p-4">
          <div className="flex items-center justify-between gap-2">
            <p className="type-heading-sm text-ink">{l.city}<span className="type-body-sm font-normal text-ink-muted">, {l.country}</span></p>
            <span className={`type-label inline-flex items-center gap-1.5 ${l.status === "live" ? "text-success" : "text-warning"}`}>
              <span className="size-1.5 rounded-full bg-current" aria-hidden="true" />{l.status === "live" ? "Live" : "Coming soon"}
            </span>
          </div>
          <p className="type-body-sm text-ink-muted">{l.products.map((p) => categoryNames[p] ?? p).join(" · ")}</p>
          <p className="type-mono-sm text-ink-subtle">{l.code.toUpperCase()}</p>
        </li>
      ))}
    </ul>
  );
}
