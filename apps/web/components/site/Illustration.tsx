import * as React from "react";
import type { IllustrationKind } from "@/lib/content/products";

/* Decorative product illustrations (aria-hidden). Pure SVG built from design tokens, so they
   are a few KB each, theme-aware, and need no image requests. One composition per product
   family; shared primitives keep a consistent visual language. */

const C = {
  primary: "var(--primary)",
  accent: "var(--accent)",
  cyan: "var(--chart-2)",
  amber: "var(--chart-3)",
  green: "var(--chart-4)",
  surface: "var(--surface-raised)",
  sunken: "var(--surface-sunken)",
  line: "var(--line)",
  strong: "var(--line-strong)",
  ink: "var(--ink)",
  muted: "var(--ink-subtle)",
  soft: "var(--primary-soft)",
};

function Stage() {
  return (
    <g>
      <defs>
        <radialGradient id="ill-glow" cx="50%" cy="55%" r="55%">
          <stop offset="0%" stopColor="var(--accent)" stopOpacity="0.28" />
          <stop offset="100%" stopColor="var(--accent)" stopOpacity="0" />
        </radialGradient>
        <pattern id="ill-grid" width="24" height="24" patternUnits="userSpaceOnUse">
          <path d="M24 0H0V24" fill="none" stroke="var(--line-glass)" strokeWidth="1" />
        </pattern>
        <linearGradient id="ill-fade" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0%" stopColor="#fff" stopOpacity="0" />
          <stop offset="35%" stopColor="#fff" stopOpacity="1" />
          <stop offset="100%" stopColor="#fff" stopOpacity="0.15" />
        </linearGradient>
        <mask id="ill-mask"><rect width="480" height="360" fill="url(#ill-fade)" /></mask>
      </defs>
      <rect width="480" height="360" fill="url(#ill-grid)" mask="url(#ill-mask)" />
      <ellipse cx="240" cy="210" rx="210" ry="150" fill="url(#ill-glow)" />
      <ellipse cx="240" cy="318" rx="170" ry="22" fill={C.sunken} stroke={C.line} />
    </g>
  );
}

function Rack({ x, y, w = 150, units = 4, accent = C.primary }: { x: number; y: number; w?: number; units?: number; accent?: string }) {
  return (
    <g>
      {Array.from({ length: units }, (_, i) => (
        <g key={i} transform={`translate(${x} ${y + i * 34})`}>
          <rect width={w} height="28" rx="6" fill={C.surface} stroke={C.strong} />
          <rect x="10" y="9" width={w * 0.45} height="10" rx="2" fill={C.sunken} stroke={C.line} />
          <circle cx={w - 30} cy="14" r="3.5" fill={i === 0 ? accent : C.green} />
          <circle cx={w - 17} cy="14" r="3.5" fill={C.muted} opacity="0.6" />
        </g>
      ))}
    </g>
  );
}

function Window({ x, y, w, h, children }: { x: number; y: number; w: number; h: number; children?: React.ReactNode }) {
  return (
    <g transform={`translate(${x} ${y})`}>
      <rect width={w} height={h} rx="12" fill={C.surface} stroke={C.strong} />
      <path d={`M0 26H${w}`} stroke={C.line} />
      <circle cx="16" cy="13" r="4" fill={C.line} />
      <circle cx="30" cy="13" r="4" fill={C.line} />
      <circle cx="44" cy="13" r="4" fill={C.line} />
      <g transform="translate(0 26)">{children}</g>
    </g>
  );
}

function Bars({ x, y, widths, color = C.line }: { x: number; y: number; widths: number[]; color?: string }) {
  return <g>{widths.map((w, i) => <rect key={i} x={x} y={y + i * 16} width={w} height="8" rx="4" fill={i === 0 ? C.primary : color} opacity={i === 0 ? 0.9 : 1} />)}</g>;
}

function Node({ x, y, r = 7, fill = C.accent }: { x: number; y: number; r?: number; fill?: string }) {
  return (
    <g>
      <circle cx={x} cy={y} r={r + 6} fill={fill} opacity="0.15" />
      <circle cx={x} cy={y} r={r} fill={fill} />
    </g>
  );
}

function Globe({ cx, cy, r }: { cx: number; cy: number; r: number }) {
  return (
    <g fill="none" stroke={C.strong}>
      <circle cx={cx} cy={cy} r={r} fill={C.surface} />
      <ellipse cx={cx} cy={cy} rx={r * 0.45} ry={r} />
      <ellipse cx={cx} cy={cy} rx={r * 0.85} ry={r} opacity="0.6" />
      <path d={`M${cx - r} ${cy}H${cx + r}M${cx - r * 0.86} ${cy - r * 0.5}H${cx + r * 0.86}M${cx - r * 0.86} ${cy + r * 0.5}H${cx + r * 0.86}`} />
    </g>
  );
}

function Cloud({ x, y, s = 1, fill = C.surface }: { x: number; y: number; s?: number; fill?: string }) {
  return (
    <path
      transform={`translate(${x} ${y}) scale(${s})`}
      d="M30 80a28 28 0 0 1-3-55.8A42 42 0 0 1 108 18a32 32 0 0 1 6 62H30Z"
      fill={fill}
      stroke={C.strong}
      strokeWidth={1.5 / s}
    />
  );
}

function Shield({ x, y, s = 1 }: { x: number; y: number; s?: number }) {
  return (
    <g transform={`translate(${x} ${y}) scale(${s})`}>
      <path d="M60 0 112 18v42c0 34-22 60-52 72C30 120 8 94 8 60V18L60 0Z" fill={C.surface} stroke={C.strong} strokeWidth="1.5" />
      <path d="M60 14 98 27v33c0 26-16 46-38 56-22-10-38-30-38-56V27l38-13Z" fill={C.soft} />
      <rect x="42" y="56" width="36" height="30" rx="5" fill={C.primary} />
      <path d="M48 56v-8a12 12 0 0 1 24 0v8" fill="none" stroke={C.primary} strokeWidth="5" strokeLinecap="round" />
      <circle cx="60" cy="70" r="4" fill={C.surface} />
    </g>
  );
}

function Link({ d, color = C.accent, dashed = false }: { d: string; color?: string; dashed?: boolean }) {
  return <path d={d} fill="none" stroke={color} strokeWidth="2" strokeLinecap="round" strokeDasharray={dashed ? "4 6" : undefined} opacity="0.8" />;
}

const scenes: Record<IllustrationKind, () => React.ReactNode> = {
  cloud: () => (
    <>
      <Cloud x={130} y={60} s={1.7} />
      <Rack x={170} y={180} w={140} units={3} />
      <Link d="M240 190V150" />
      <Node x={240} y={150} />
      <Node x={150} y={120} r={5} fill={C.cyan} />
      <Node x={340} y={110} r={5} fill={C.cyan} />
    </>
  ),
  shared: () => (
    <>
      <Rack x={165} y={150} w={150} units={4} />
      {[110, 190, 290, 370].map((x, i) => (
        <g key={x}>
          <Link d={`M${x} 100 L240 150`} color={C.strong} dashed />
          <Window x={x - 34} y={62} w={68} h={50}><Bars x={10} y={6} widths={[30, 44]} /></Window>
          {i === 1 ? <Node x={x} y={58} r={4} /> : null}
        </g>
      ))}
    </>
  ),
  wordpress: () => (
    <>
      <Window x={110} y={70} w={260} h={190}>
        <rect x="18" y="16" width="120" height="70" rx="8" fill={C.soft} />
        <Bars x={154} y={20} widths={[80, 70, 88, 60]} />
        <rect x="18" y="100" width="70" height="44" rx="6" fill={C.sunken} />
        <rect x="96" y="100" width="70" height="44" rx="6" fill={C.sunken} />
        <rect x="174" y="100" width="70" height="44" rx="6" fill={C.sunken} />
      </Window>
      <g transform="translate(320 220)">
        <circle r="34" fill={C.primary} />
        <path d="M-14 -4l10 14 18-22" fill="none" stroke="var(--primary-ink)" strokeWidth="6" strokeLinecap="round" strokeLinejoin="round" />
      </g>
    </>
  ),
  reseller: () => (
    <>
      <Rack x={175} y={190} w={130} units={3} accent={C.accent} />
      {[[90, 80], [200, 50], [310, 80]].map(([x, y], i) => (
        <g key={i}>
          <Link d={`M${x + 40} ${y + 60} Q${x + 40} 170 240 190`} color={[C.primary, C.accent, C.cyan][i]} />
          <Window x={x} y={y} w={80} h={60}><Bars x={10} y={8} widths={[40, 56]} /></Window>
        </g>
      ))}
    </>
  ),
  business: () => (
    <>
      <Window x={90} y={60} w={300} h={200}>
        <path d="M20 140 70 110 120 120 170 80 220 90 270 40" fill="none" stroke={C.primary} strokeWidth="4" strokeLinecap="round" strokeLinejoin="round" />
        <path d="M20 140 70 110 120 120 170 80 220 90 270 40V160H20Z" fill={C.primary} opacity="0.1" />
        <Bars x={20} y={8} widths={[90, 60]} />
      </Window>
      <Shield x={320} y={180} s={0.7} />
    </>
  ),
  vps: () => (
    <>
      <Rack x={110} y={120} w={140} units={4} />
      <Window x={250} y={80} w={150} h={150}>
        <text x="14" y="30" fontFamily="var(--font-mono-stack)" fontSize="12" fill={C.green}>$ ssh root@vps</text>
        <text x="14" y="52" fontFamily="var(--font-mono-stack)" fontSize="12" fill={C.muted}># apt update</text>
        <text x="14" y="74" fontFamily="var(--font-mono-stack)" fontSize="12" fill={C.muted}># systemctl</text>
        <rect x="14" y="88" width="8" height="14" fill={C.primary} />
      </Window>
    </>
  ),
  vds: () => (
    <>
      <g transform="translate(140 80)">
        <rect width="200" height="200" rx="18" fill={C.surface} stroke={C.strong} />
        {Array.from({ length: 16 }, (_, i) => (
          <rect key={i} x={24 + (i % 4) * 40} y={24 + Math.floor(i / 4) * 40} width="32" height="32" rx="6" fill={i < 6 ? C.primary : C.sunken} stroke={i < 6 ? "none" : C.line} />
        ))}
      </g>
      <text x="240" y="306" textAnchor="middle" fontFamily="var(--font-mono-stack)" fontSize="12" fill={C.muted}>reserved cores</text>
    </>
  ),
  dedicated: () => (
    <>
      <g transform="translate(150 50)">
        <rect width="180" height="250" rx="14" fill={C.surface} stroke={C.strong} />
        <Rack x={15} y={18} w={150} units={6} />
        <rect x="15" y="228" width="150" height="8" rx="4" fill={C.sunken} />
      </g>
      <Node x={360} y={90} r={6} fill={C.green} />
    </>
  ),
  gpu: () => (
    <>
      <g transform="translate(90 110)">
        <rect width="300" height="130" rx="14" fill={C.surface} stroke={C.strong} />
        {[80, 220].map((cx) => (
          <g key={cx}>
            <circle cx={cx} cy="65" r="46" fill={C.sunken} stroke={C.line} />
            {Array.from({ length: 6 }, (_, i) => (
              <path key={i} d={`M${cx} 65 L${cx + 40 * Math.cos((i * Math.PI) / 3)} ${65 + 40 * Math.sin((i * Math.PI) / 3)}`} stroke={C.primary} strokeWidth="6" strokeLinecap="round" opacity="0.7" />
            ))}
            <circle cx={cx} cy="65" r="10" fill={C.accent} />
          </g>
        ))}
        <rect x="300" y="30" width="14" height="70" rx="3" fill={C.line} />
        {Array.from({ length: 8 }, (_, i) => <rect key={i} x={30 + i * 32} y="130" width="18" height="10" fill={C.amber} />)}
      </g>
    </>
  ),
  custom: () => (
    <>
      <g transform="translate(110 70)">
        <rect width="260" height="190" rx="14" fill={C.surface} stroke={C.strong} />
        {[["CPU", 0.7], ["RAM", 0.5], ["NVMe", 0.85], ["GPU", 0.35]].map(([label, v], i) => (
          <g key={label as string} transform={`translate(22 ${28 + i * 40})`}>
            <text y="4" fontFamily="var(--font-mono-stack)" fontSize="12" fill={C.muted}>{label as string}</text>
            <rect x="56" y="-6" width="160" height="10" rx="5" fill={C.sunken} />
            <rect x="56" y="-6" width={160 * (v as number)} height="10" rx="5" fill={i === 3 ? C.accent : C.primary} />
            <circle cx={56 + 160 * (v as number)} cy="-1" r="8" fill={C.surface} stroke={C.primary} strokeWidth="3" />
          </g>
        ))}
      </g>
    </>
  ),
  email: () => (
    <>
      <g transform="translate(130 90)">
        <rect width="220" height="150" rx="14" fill={C.surface} stroke={C.strong} />
        <path d="M0 14 110 90 220 14" fill="none" stroke={C.primary} strokeWidth="4" strokeLinejoin="round" />
      </g>
      <g transform="translate(320 200)"><circle r="30" fill={C.green} /><path d="M-12 0l8 9 16-18" fill="none" stroke="#fff" strokeWidth="5" strokeLinecap="round" strokeLinejoin="round" /></g>
      <Link d="M70 120 H125" color={C.cyan} dashed />
      <Link d="M50 160 H125" color={C.cyan} dashed />
    </>
  ),
  ssl: () => (
    <>
      <Window x={70} y={110} w={220} h={130}><Bars x={18} y={20} widths={[120, 160, 90]} /></Window>
      <Shield x={260} y={70} s={1.3} />
    </>
  ),
  cdn: () => (
    <>
      <Globe cx={240} cy={180} r={110} />
      {[[150, 110], [330, 120], [180, 250], [320, 240], [240, 70]].map(([x, y], i) => (
        <g key={i}><Link d={`M240 180 L${x} ${y}`} color={C.cyan} /><Node x={x} y={y} r={6} fill={i === 4 ? C.accent : C.cyan} /></g>
      ))}
      <Node x={240} y={180} r={9} />
    </>
  ),
  backup: () => (
    <>
      <Rack x={80} y={130} w={130} units={3} />
      <g transform="translate(290 110)">
        <path d="M0 20c0-11 31-20 70-20s70 9 70 20v110c0 11-31 20-70 20S0 141 0 130Z" fill={C.surface} stroke={C.strong} />
        <ellipse cx="70" cy="20" rx="70" ry="20" fill={C.soft} stroke={C.strong} />
        <path d="M0 60c0 11 31 20 70 20s70-9 70-20M0 98c0 11 31 20 70 20s70-9 70-20" fill="none" stroke={C.line} />
      </g>
      <Link d="M215 170 C250 150 260 150 285 160" color={C.primary} />
      <Link d="M285 230 C260 250 250 250 215 225" color={C.green} dashed />
    </>
  ),
  managed: () => (
    <>
      <Rack x={95} y={140} w={120} units={3} />
      <Rack x={265} y={140} w={120} units={3} accent={C.cyan} />
      <Window x={150} y={40} w={180} h={80}>
        <path d="M14 36 44 28 74 34 104 16 134 22 164 10" fill="none" stroke={C.green} strokeWidth="3" strokeLinecap="round" />
      </Window>
      <Link d="M200 120 L155 140M280 120 L325 140" color={C.strong} dashed />
      <g transform="translate(240 270)"><circle r="22" fill={C.primary} /><circle r="8" fill={C.surface} /></g>
    </>
  ),
  domain: () => (
    <>
      <Window x={70} y={110} w={340} h={110}>
        <rect x="18" y="20" width="230" height="40" rx="10" fill={C.sunken} stroke={C.line} />
        <text x="34" y="46" fontFamily="var(--font-mono-stack)" fontSize="16" fill={C.ink}>yourbrand<tspan fill={C.primary}>.com</tspan></text>
        <rect x="258" y="20" width="64" height="40" rx="10" fill={C.primary} />
      </Window>
      <Globe cx={360} cy={250} r={44} />
    </>
  ),
  transfer: () => (
    <>
      <Window x={60} y={110} w={140} h={100}><Bars x={16} y={16} widths={[70, 100]} /></Window>
      <Window x={280} y={110} w={140} h={100}><Bars x={16} y={16} widths={[90, 60]} /></Window>
      <Link d="M205 150 H275" color={C.primary} />
      <path d="M262 140 276 150 262 160" fill="none" stroke={C.primary} strokeWidth="2.5" strokeLinecap="round" />
      <Link d="M275 180 H205" color={C.strong} dashed />
    </>
  ),
  enterprise: () => (
    <>
      {[[100, 90], [240, 60], [380, 90], [130, 230], [350, 230]].map(([x, y], i, arr) => (
        <g key={i}>{arr.map(([x2, y2], j) => (j > i ? <Link key={j} d={`M${x} ${y} L${x2} ${y2}`} color={C.strong} /> : null))}</g>
      ))}
      <Rack x={180} y={150} w={120} units={3} />
      {[[100, 90], [240, 60], [380, 90], [130, 230], [350, 230]].map(([x, y], i) => <Node key={i} x={x} y={y} r={7} fill={i % 2 ? C.cyan : C.accent} />)}
    </>
  ),
  globe: () => (
    <>
      <Globe cx={240} cy={180} r={120} />
      {[[190, 130], [300, 150], [250, 220], [160, 200]].map(([x, y], i) => <Node key={i} x={x} y={y} r={6} />)}
    </>
  ),
};

export function Illustration({ kind, className }: { kind: IllustrationKind; className?: string }) {
  const Scene = scenes[kind];
  return (
    <svg viewBox="0 0 480 360" className={className} aria-hidden="true" focusable="false">
      <Stage />
      <g className="nc-float">{Scene()}</g>
    </svg>
  );
}
