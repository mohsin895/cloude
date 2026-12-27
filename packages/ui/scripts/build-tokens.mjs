// Generates CSS variables, typed TS values and the docs tokens.json from tokens/source.mjs,
// and fails if any text/background pair drops below WCAG contrast targets.
import { writeFileSync, mkdirSync } from "node:fs";
import { dirname, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import * as T from "../tokens/source.mjs";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const out = (p, s) => {
  const f = resolve(root, p);
  mkdirSync(dirname(f), { recursive: true });
  writeFileSync(f, s);
  console.log("wrote", p);
};

const px = (n) => `${n}px`;
const bez = (a) => `cubic-bezier(${a.join(", ")})`;

// ---------- CSS ----------
const lines = [];
lines.push("/* NELSIS CLOUD tokens — generated from tokens/source.mjs. Do not edit. */");
lines.push(':root, [data-theme="light"] {');
lines.push("  color-scheme: light;");
for (const [k, v] of Object.entries(T.palette)) lines.push(`  --${k}: ${v};`);
for (const [k, [l]] of Object.entries(T.semantic)) lines.push(`  --${k}: ${l};`);
for (const [k, [l]] of Object.entries(T.shadows)) lines.push(`  --${k}: ${l};`);
lines.push("}");
lines.push('[data-theme="dark"] {');
lines.push("  color-scheme: dark;");
for (const [k, [, d]] of Object.entries(T.semantic)) lines.push(`  --${k}: ${d};`);
for (const [k, [, d]] of Object.entries(T.shadows)) lines.push(`  --${k}: ${d};`);
lines.push("}");
lines.push(":root {");
for (const [k, v] of Object.entries(T.typography.families)) lines.push(`  --font-${k}-stack: ${v};`);
for (const [k, [v]] of Object.entries(T.spacing)) lines.push(`  --${k.replace(".", "\\.")}: ${v};`);
for (const [k, [v]] of Object.entries(T.radius)) lines.push(`  --${k}: ${v};`);
for (const [k, [v]] of Object.entries(T.zIndex)) lines.push(`  --${k}: ${v};`);
for (const [k, v] of Object.entries(T.motion.duration)) lines.push(`  --duration-${k}: ${v}ms;`);
for (const [k, v] of Object.entries(T.motion.easing)) lines.push(`  --ease-${k}: ${bez(v)};`);
lines.push("}");
lines.push("@media (prefers-reduced-motion: reduce) {");
lines.push("  :root {");
for (const k of Object.keys(T.motion.duration)) lines.push(`    --duration-${k}: 1ms;`);
lines.push("  }");
lines.push("}");
out("src/styles/tokens.css", lines.join("\n") + "\n");

// ---------- Type styles as Tailwind utilities (so md:type-display-2xl works) ----------
const typ = ["/* NELSIS type styles — generated from tokens/source.mjs. Tailwind v4 utilities: use with variants (md:type-display-xl). */"];
for (const [k, [fam, size, lh, w, ls]] of Object.entries(T.typography.styles)) {
  typ.push(`@utility type-${k} {\n  font-family: var(--font-${fam}-stack);\n  font-size: ${px(size)};\n  line-height: ${px(lh)};\n  font-weight: ${w};\n  letter-spacing: ${ls};${k === "overline" ? "\n  text-transform: uppercase;" : ""}\n}`);
}
out("src/styles/typography.css", typ.join("\n") + "\n");

// ---------- TS ----------
const ts = `/* Generated from tokens/source.mjs. Do not edit. */
export const palette = ${JSON.stringify(T.palette, null, 2)} as const;
export const color = {
  light: ${JSON.stringify(Object.fromEntries(Object.entries(T.semantic).map(([k, [l]]) => [k, l])), null, 2)},
  dark: ${JSON.stringify(Object.fromEntries(Object.entries(T.semantic).map(([k, [, d]]) => [k, d])), null, 2)},
} as const;
export type ColorToken = keyof typeof color.light;
export type ThemeId = "light" | "dark";
export const breakpoints = ${JSON.stringify(Object.fromEntries(Object.entries(T.breakpoints).map(([k, [v]]) => [k.replace("bp-", ""), parseInt(v)])), null, 2)} as const;
export const duration = ${JSON.stringify(T.motion.duration, null, 2)} as const;
export const easing = ${JSON.stringify(T.motion.easing, null, 2)} as unknown as Record<"standard" | "enter" | "exit" | "emphasized", [number, number, number, number]>;
`;
out("src/tokens/tokens.generated.ts", ts);

// ---------- docs tokens.json ----------
const doc = {
  name: "NELSIS CLOUD",
  version: 1,
  color: {
    themes: T.themes,
    tokens: [
      ...Object.entries(T.semantic).map(([name, [light, dark, usage]]) => ({ name, value: { light, dark }, usage })),
      ...Object.entries(T.palette).map(([name, value]) => ({ name, value, usage: name === "brand-600" ? "Nelsis logo violet. Raw palette: reach it through semantic tokens." : "Raw palette step. Use semantic tokens in components." })),
    ],
  },
  type: {
    fonts: [],
    families: T.typography.families,
    groups: [
      { name: "Display", family: "display", styles: [] },
      { name: "Text", family: "sans", styles: [] },
      { name: "Mono", family: "mono", styles: [] },
    ],
  },
  spacing: { tokens: Object.entries(T.spacing).map(([name, [value, usage]]) => ({ name, value, usage })) },
  radius: { tokens: Object.entries(T.radius).map(([name, [value, usage]]) => ({ name, value, usage })) },
  shadow: { tokens: Object.entries(T.shadows).map(([name, [light, dark, usage]]) => ({ name, value: { light, dark }, usage })) },
  breakpoint: { note: "Mobile-first min-width breakpoints.", tokens: Object.entries(T.breakpoints).map(([name, [value, usage]]) => ({ name, value, usage })) },
  zIndex: { tokens: Object.entries(T.zIndex).map(([name, [value, usage]]) => ({ name, value, usage })) },
};
const groupOf = { display: 0, sans: 1, mono: 2 };
for (const [name, [fam, size, lh, w, ls, usage]] of Object.entries(T.typography.styles)) {
  doc.type.groups[groupOf[fam]].styles.push({ name, fontSize: px(size), lineHeight: px(lh), fontWeight: w, letterSpacing: ls === "0" ? "0px" : ls, usage });
}
out("design-system/project/tokens.json", JSON.stringify(doc, null, 2) + "\n");

// ---------- contrast audit ----------
const hex = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16) / 255);
const lum = (h) => {
  const [r, g, b] = hex(h).map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const ratio = (a, b) => {
  const [x, y] = [lum(a), lum(b)].sort((m, n) => n - m);
  return (x + 0.05) / (y + 0.05);
};
const pairs = [
  ["ink", "canvas", 4.5], ["ink", "surface", 4.5], ["ink-muted", "canvas", 4.5], ["ink-muted", "surface", 4.5],
  ["ink-subtle", "canvas", 4.5], ["ink-subtle", "surface", 4.5], ["primary-ink", "primary", 4.5], ["primary", "canvas", 4.5],
  ["primary", "surface", 4.5], ["primary-soft-ink", "primary-soft", 4.5], ["accent-ink", "accent", 4.5],
  ["success", "success-soft", 4.5], ["warning", "warning-soft", 4.5], ["danger", "danger-soft", 4.5], ["info", "info-soft", 4.5],
  ["success", "surface", 4.5], ["warning", "surface", 4.5], ["danger", "surface", 4.5], ["info", "surface", 4.5],
  ["danger-ink", "danger", 4.5], ["line-strong", "surface", 3], ["ring", "canvas", 3], ["ring", "surface", 3],
  ["ink", "surface-raised", 4.5], ["ink-muted", "surface-raised", 4.5], ["ink-muted", "surface-sunken", 4.5], ["ink-subtle", "surface-sunken", 4.5], ["ink-subtle", "canvas-subtle", 4.5],
];
let fail = 0;
for (const theme of [0, 1]) {
  for (const [fg, bg, min] of pairs) {
    const r = ratio(T.semantic[fg][theme], T.semantic[bg][theme]);
    if (r < min) { fail++; console.log(`FAIL ${T.themes[theme].id}: ${fg} on ${bg} = ${r.toFixed(2)} (< ${min})`); }
  }
}
console.log(fail ? `${fail} contrast failures` : `contrast: all ${pairs.length * 2} pairs pass`);
if (fail) process.exit(1);
