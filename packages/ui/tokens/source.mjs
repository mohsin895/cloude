// NELSIS CLOUD design tokens: the single source of truth.
// `npm run tokens` turns this file into:
//   src/styles/tokens.css        CSS custom properties (light + dark)
//   src/tokens/tokens.generated.ts typed values for TS/JS (charts, canvas, 3D)
//   design-system/project/tokens.json the documentation site's token file
// Edit values here only. Brand anchor: logo violet #6927EE (measured from the supplied logo), wordmark plum #311646.

export const themes = [
  { id: "light", name: "Light" },
  { id: "dark", name: "Dark" },
];

// Raw palette: never used directly in components; semantic tokens point at these.
export const palette = {
  "brand-50": "#f5f0ff",
  "brand-100": "#ece4ff",
  "brand-200": "#dccfff",
  "brand-300": "#c2abfb",
  "brand-400": "#a082f6",
  "brand-500": "#8450f2",
  "brand-600": "#6927ee", // Nelsis logo violet
  "brand-700": "#5a1fd1",
  "brand-800": "#4a1aa8",
  "brand-900": "#311646", // logo wordmark plum
  "brand-950": "#1d0c2c",

  "violet-200": "#ddd2ff",
  "violet-300": "#c3b0ff",
  "violet-400": "#a687ff",
  "violet-500": "#8a5cff", // electric violet
  "violet-600": "#6927ee",
  "violet-700": "#5a2fcc",

  "navy-600": "#2b3566",
  "navy-700": "#1d2650",
  "navy-800": "#131a3b",
  "navy-850": "#0f1532",
  "navy-900": "#0b1026",
  "navy-950": "#070a1a", // midnight

  "gray-0": "#ffffff",
  "gray-25": "#fbfbfd",
  "gray-50": "#f5f5f9",
  "gray-100": "#ececf3",
  "gray-200": "#dcdce7",
  "gray-300": "#c3c3d2",
  "gray-400": "#9b9bb0",
  "gray-500": "#727289",
  "gray-600": "#55556b",
  "gray-700": "#3d3d50",
  "gray-800": "#292938",
  "gray-900": "#191925",

  "green-400": "#4ade9a",
  "green-600": "#14804a",
  "amber-400": "#fbbf4d",
  "amber-600": "#a35c00",
  "red-400": "#ff7a86",
  "red-600": "#c42b3a",
  "cyan-400": "#5cc8f0",
  "cyan-600": "#0b6f9c",
};

// Semantic colour tokens: [light, dark, usage]. Components use ONLY these.
export const semantic = {
  canvas: ["#fbfbfd", "#070a1a", "Page background."],
  "canvas-subtle": ["#f5f5f9", "#0b1026", "Alternating sections, sidebar background."],
  surface: ["#ffffff", "#0f1532", "Cards, inputs, table rows."],
  "surface-raised": ["#ffffff", "#131a3b", "Menus, modals, drawers, toasts: anything above a card."],
  "surface-sunken": ["#f5f5f9", "#0b1026", "Wells: code blocks, table headers, input groups."],
  "surface-glass": ["rgba(255,255,255,0.72)", "rgba(19,26,59,0.62)", "Glass panels; always paired with backdrop blur and line-glass."],
  line: ["#dcdce7", "#232c58", "Default borders and dividers."],
  "line-strong": ["#8a8aa0", "#5d68a6", "Input borders and control outlines (3:1 against surface)."],
  "line-glass": ["rgba(105,39,238,0.14)", "rgba(166,135,255,0.18)", "Hairline border on glass panels."],
  ink: ["#191925", "#eef0fb", "Primary text."],
  "ink-muted": ["#55556b", "#a9aed0", "Secondary text, labels, table metadata."],
  "ink-subtle": ["#6a6a80", "#8189b5", "Placeholders, captions, disabled text (4.5:1 on canvas)."],
  "ink-inverse": ["#ffffff", "#070a1a", "Text on ink-coloured backgrounds."],
  primary: ["#6927ee", "#a687ff", "Primary buttons, links, selected states. Logo violet in light, a lighter tint of it in dark."],
  "primary-hover": ["#5a1fd1", "#c3b0ff", "Hover state of primary."],
  "primary-ink": ["#ffffff", "#070a1a", "Text and icons on primary."],
  "primary-soft": ["#efe8ff", "#221a4a", "Selected rows, active nav items, soft badges."],
  "primary-soft-ink": ["#4a1aa8", "#c3b0ff", "Text on primary-soft."],
  accent: ["#8450f2", "#7a4bff", "Electric violet highlight: focus glow, charts, live indicators. Not for body text on canvas in dark."],
  "accent-ink": ["#ffffff", "#ffffff", "Text on accent."],
  ring: ["#6927ee", "#a687ff", "Focus ring (3:1 against canvas and surface)."],
  success: ["#11743f", "#4ade9a", "Success icons and text; service Active."],
  "success-soft": ["#e3f5eb", "#0f2e25", "Success background."],
  warning: ["#a35c00", "#fbbf4d", "Warning icons and text; invoice due soon, service Pending."],
  "warning-soft": ["#fdf0dc", "#33270f", "Warning background."],
  danger: ["#c42b3a", "#ff7a86", "Errors, destructive actions, service Suspended."],
  "danger-soft": ["#fde6e8", "#3a1520", "Danger background."],
  "danger-ink": ["#ffffff", "#070a1a", "Text on a danger-filled button."],
  info: ["#0b6f9c", "#5cc8f0", "Informational icons and text; provisioning."],
  "info-soft": ["#e1f1f9", "#0d2638", "Info background."],
  "chart-1": ["#6927ee", "#a687ff", "Data series 1."],
  "chart-2": ["#0b6f9c", "#5cc8f0", "Data series 2."],
  "chart-3": ["#a35c00", "#fbbf4d", "Data series 3."],
  "chart-4": ["#14804a", "#4ade9a", "Data series 4."],
  "chart-grid": ["#ececf3", "#1d2650", "Chart gridlines."],
};

export const shadows = {
  "shadow-xs": ["0 1px 2px rgba(25,25,37,0.06)", "0 1px 2px rgba(0,0,0,0.4)", "Inputs, small chips."],
  "shadow-sm": ["0 1px 3px rgba(25,25,37,0.08), 0 1px 2px rgba(25,25,37,0.04)", "0 1px 3px rgba(0,0,0,0.5)", "Cards at rest."],
  "shadow-md": ["0 8px 24px -6px rgba(49,22,70,0.14), 0 2px 6px rgba(25,25,37,0.06)", "0 8px 24px -6px rgba(0,0,0,0.6), 0 0 0 1px rgba(166,135,255,0.06)", "Hovered cards, dropdowns."],
  "shadow-lg": ["0 24px 48px -12px rgba(49,22,70,0.22), 0 4px 12px rgba(25,25,37,0.08)", "0 24px 48px -12px rgba(0,0,0,0.7), 0 0 0 1px rgba(166,135,255,0.08)", "Modals, drawers, toasts."],
  "shadow-glow": ["0 0 0 1px rgba(105,39,238,0.25), 0 8px 32px -8px rgba(105,39,238,0.35)", "0 0 0 1px rgba(166,135,255,0.35), 0 8px 40px -8px rgba(138,92,255,0.55)", "Featured plan card, primary hero CTA. Max one per view."],
};

export const typography = {
  families: {
    display: '"Sora", "Sora Variable", "Hind Siliguri", ui-sans-serif, system-ui, sans-serif',
    sans: '"Geist", "Geist Variable", "Hind Siliguri", ui-sans-serif, system-ui, sans-serif',
    mono: '"Geist Mono", "Geist Mono Variable", ui-monospace, SFMono-Regular, Menlo, monospace',
  },
  // name: [family, size px, line height px, weight, letterSpacing, usage]
  styles: {
    "display-2xl": ["display", 72, 76, 600, "-0.03em", "Marketing hero only (desktop). Steps down to display-xl below 768px."],
    "display-xl": ["display", 56, 60, 600, "-0.03em", "Section heroes."],
    "display-lg": ["display", 44, 48, 600, "-0.02em", "Page heroes, pricing headline."],
    "heading-xl": ["display", 32, 38, 600, "-0.02em", "Portal page titles."],
    "heading-lg": ["display", 24, 30, 600, "-0.01em", "Section titles."],
    "heading-md": ["sans", 20, 28, 600, "-0.01em", "Card titles, modal titles."],
    "heading-sm": ["sans", 16, 24, 600, "0", "Sub-sections, table group headers."],
    "body-lg": ["sans", 18, 28, 400, "0", "Marketing paragraphs."],
    "body-md": ["sans", 15, 24, 400, "0", "Default UI text."],
    "body-sm": ["sans", 13, 20, 400, "0", "Table cells, helper text."],
    label: ["sans", 13, 18, 500, "0.01em", "Form labels, buttons, tabs."],
    overline: ["sans", 11, 16, 600, "0.12em", "Eyebrows above headings, table column headers. Uppercase."],
    "mono-md": ["mono", 14, 22, 400, "0", "IPs, hostnames, API keys, code."],
    "mono-sm": ["mono", 12, 18, 400, "0", "Inline code, IDs, invoice numbers."],
  },
};

// 4px base grid.
export const spacing = {
  "space-0": ["0px", "No gap."],
  "space-0.5": ["2px", "Icon-to-badge nudges."],
  "space-1": ["4px", "Tight inline gaps."],
  "space-2": ["8px", "Icon-to-label gap, compact stacks."],
  "space-3": ["12px", "Input padding, small card gaps."],
  "space-4": ["16px", "Default gap; card padding on mobile."],
  "space-5": ["20px", "Form field stacks."],
  "space-6": ["24px", "Card padding on desktop."],
  "space-8": ["32px", "Between card groups."],
  "space-10": ["40px", "Section padding on mobile."],
  "space-12": ["48px", "Page header spacing."],
  "space-16": ["64px", "Section padding on tablet."],
  "space-24": ["96px", "Section padding on desktop marketing pages."],
  "space-32": ["128px", "Hero vertical padding."],
};

export const radius = {
  "radius-xs": ["4px", "Badges, checkboxes."],
  "radius-sm": ["6px", "Small buttons, chips, tooltips."],
  "radius-md": ["10px", "Buttons, inputs."],
  "radius-lg": ["14px", "Cards, table containers."],
  "radius-xl": ["20px", "Modals, drawers, glass panels."],
  "radius-2xl": ["28px", "Marketing feature panels."],
  "radius-full": ["9999px", "Pills, avatars, switches."],
};

export const breakpoints = {
  "bp-sm": ["640px", "Large phones landscape."],
  "bp-md": ["768px", "Tablets: sidebar collapses to drawer below this."],
  "bp-lg": ["1024px", "Laptops: portal sidebar visible."],
  "bp-xl": ["1280px", "Desktops: max content width 1200px."],
  "bp-2xl": ["1536px", "Wide screens: marketing grid widens."],
};

export const zIndex = {
  "z-base": ["0", "Content."],
  "z-sticky": ["20", "Sticky table headers, sticky nav."],
  "z-dropdown": ["30", "Menus, popovers."],
  "z-drawer": ["40", "Drawers and their backdrop."],
  "z-modal": ["50", "Modals."],
  "z-toast": ["60", "Toasts: always on top."],
};

// Motion (not part of the docs token file: documented in the README).
export const motion = {
  duration: { instant: 80, fast: 140, base: 220, slow: 360, cinematic: 900 },
  easing: {
    standard: [0.2, 0, 0, 1],
    enter: [0, 0, 0, 1],
    exit: [0.3, 0, 1, 1],
    emphasized: [0.2, 0, 0, 1.15],
  },
};
