# NELSIS CLOUD

The design system for NELSIS CLOUD by Nelsis Limited: the public website, customer portal, admin control center and developer portal. *Beyond Hosting. Complete Cloud Infrastructure.*

It is built in code first. The source of truth is the `@nelsis/ui` package (Next.js, TypeScript, Tailwind CSS v4, Framer Motion, GSAP, React Three Fiber). This page documents the same tokens and components, rendered live.

## Principles

1. **Infrastructure people can trust.** Precise, calm, legible. Numbers, IPs and states are always exact and readable; nothing important hides behind animation.
2. **Cinematic where it sells, quiet where it works.** The marketing site may use 3D, glass and sequenced motion. The portal and admin are dense, fast and still.
3. **One brand, two registers.** Light mode leads with Nelsis plum on bright surfaces; dark mode moves into midnight navy with electric violet. Same components, same tokens.
4. **Accessible by construction.** Contrast is checked when tokens build; focus, keyboard and reduced-motion behaviour are part of every component, not an afterthought.

## Voice and content

- Plain, direct, specific. "Your VPS is ready", not "Congratulations! Your amazing server has been provisioned!"
- Buttons are verbs in sentence case: "Pay invoice", "Deploy server", "Renew now".
- Errors say how to fix it: "Enter an email address like name@company.com".
- Money always shows its currency: `৳28,800` (BDT, lakh grouping) or `$420` (USD). Use `formatMoney`.
- Infrastructure values (IPs, hostnames, API keys, invoice numbers) are set in the mono face.
- No exclamation marks in the product UI, no emoji, no "simply" or "just".
- Never claim the platform is "unhackable" or "100% secure".
- English first; Bangla is supported in every font stack. Mark Bangla text with `lang="bn"`.

## Color

Components use **semantic tokens only**; each has a light and a dark value. Raw palette steps (`plum-*`, `violet-*`, `navy-*`, `gray-*`) exist for charts and illustrations, never for UI.

| Role | Tokens | Rule |
| --- | --- | --- |
| Brand | `primary`, `primary-hover`, `primary-ink`, `primary-soft`, `primary-soft-ink` | Plum `#6927EE` in light, electric violet in dark. Primary buttons, links, selection. |
| Accent | `accent`, `accent-ink`, `ring` | Electric violet for focus, live indicators and chart highlights. Not for body text. |
| Surfaces | `canvas`, `canvas-subtle`, `surface`, `surface-raised`, `surface-sunken`, `surface-glass` | Page → card → overlay. Glass only with backdrop blur and `line-glass`. |
| Lines | `line`, `line-strong`, `line-glass` | `line` for dividers, `line-strong` for control borders (3:1). |
| Text | `ink`, `ink-muted`, `ink-subtle`, `ink-inverse` | All pass 4.5:1 on `canvas`, `surface` and `surface-raised` in both themes. |
| Status | `success`, `warning`, `danger`, `info` and their `-soft` backgrounds | Always paired with text or an icon. `danger-ink` for text on filled danger buttons. |
| Data | `chart-1` … `chart-4`, `chart-grid` | Series order: plum/violet, cyan, amber, green. |

The build fails if any of 26 text/background pairs drops below WCAG 2.2 AA in either theme.

## Typography

| Family | Token | Use |
| --- | --- | --- |
| Sora | `--font-display` | Headlines, big numbers, the wordmark. |
| Geist | `--font-sans` | All interface text. |
| Geist Mono | `--font-mono` | IPs, hostnames, keys, IDs, code. |
| Hind Siliguri | in every stack | Bangla glyphs at matching weight. |

Type styles are named, not sized ad hoc: `display-2xl` (hero, desktop only) down to `overline`. In code they are Tailwind utilities, so they respond to breakpoints: `type-display-lg sm:type-display-xl xl:type-display-2xl`. Body text is `body-md` (15/24). Numbers in tables and KPIs use tabular figures.

## Spacing, grid and layout

- 4px base unit: `space-1` (4) to `space-32` (128). Card padding `space-5`/`space-6`; section padding `space-10` mobile, `space-24` desktop marketing.
- 12-column grid; gutters 16px on mobile, 24px from `bp-md`. Max content width 1200px (marketing, portal), 1320px for data-dense admin screens.
- Radius: `radius-md` (10) for controls, `radius-lg` (14) for cards and tables, `radius-xl` (20) for modals, drawers and glass panels, `radius-full` for pills.

## Elevation and glass

Five shadow tokens, all theme-aware: `shadow-xs` (inputs), `shadow-sm` (cards at rest), `shadow-md` (hover, dropdowns), `shadow-lg` (modals, drawers, toasts) and `shadow-glow` (one featured element per view). In code they are the `elevation-*` utilities.

Glass (`nc-glass`) is `surface-glass` + 18px backdrop blur + a `line-glass` hairline. Use it for the floating top nav, hero search, and cards over the 3D scene or gridlines. It falls back to `surface-raised` without backdrop-filter support or under `prefers-reduced-transparency`.

## Iconography

- Base set: [Lucide](https://lucide.dev) (ISC licence), 24px grid, 1.75 stroke (2 at 16px and below), round caps and joins.
- Four NELSIS glyphs drawn to the same grid: GPU, VDS, dedicated server, cloud node (see Assets › Icons).
- Always use the registry name through `<Icon name="vps" />` so product icons stay consistent: `hosting`, `vps`, `vds`, `dedicated`, `gpu`, `cloud`, `domain`, `email`, `ssl`, `backup`, `cdn`, `storage`, plus portal and action icons.
- Sizes are tokens: `xs` 14, `sm` 16, `md` 18 (UI default), `lg` 20, `xl` 24. Decorative icons are `aria-hidden`; standalone meaningful icons take a `label`.

## Motion

| Token | Value | Use |
| --- | --- | --- |
| `duration-instant` | 80ms | Colour and opacity on press. |
| `duration-fast` | 140ms | Hover, focus, toggles. |
| `duration-base` | 220ms | Modals in, tabs, menus. |
| `duration-slow` | 360ms | Drawers, toasts, reveals. |
| `duration-cinematic` | 900ms | Marketing sequences only, once per section. |
| `ease-standard` | cubic-bezier(0.2, 0, 0, 1) | Most transitions. |
| `ease-enter` | cubic-bezier(0, 0, 0, 1) | Things arriving. |
| `ease-exit` | cubic-bezier(0.3, 0, 1, 1) | Things leaving (about 70% of the enter time). |
| `ease-emphasized` | cubic-bezier(0.2, 0, 0, 1.15) | Toggles and toasts: a slight settle. |

Which tool for which job:

- **CSS transitions**: hover, focus, colour, size changes on every component.
- **Framer Motion** (`@nelsis/ui/motion`): entrances and lists: `Reveal`, `Stagger`/`StaggerItem`, `CountUp`, plus `fadeUp`, `scaleIn` and other presets.
- **GSAP** (`useGsapTimeline`): one-off cinematic and scroll-linked marketing sequences. Loaded on demand, scoped to one container, cleaned up on unmount.
- **React Three Fiber** (`@nelsis/ui/three`): at most one 3D scene per page (the `CloudSceneLazy` globe). It loads only near the viewport on capable devices, pauses when off-screen or the tab is hidden, and shows a static fallback on low-memory devices, Save-Data or without WebGL.

Rules: move 24px or less, scale between 0.96 and 1, no rotation in UI. With `prefers-reduced-motion`, durations collapse to 1ms, GSAP sequences are skipped, the globe stops turning, and content is shown in place.

## Responsive

Mobile-first breakpoints: `bp-sm` 640, `bp-md` 768, `bp-lg` 1024, `bp-xl` 1280, `bp-2xl` 1536. Design at 375px first.

- Below `md`: single column, top nav collapses to a menu, modal actions stack (primary on top), drawers go full width.
- `md`: nav links appear; tables show secondary columns.
- `lg`: the portal sidebar becomes visible (below it, the same sidebar opens in a drawer).
- `xl`: four-column KPI rows.
- Touch targets are at least 40px, primary actions 44px on touch layouts. The hero headline steps `display-lg` → `display-xl` → `display-2xl`.

## Accessibility

Target: WCAG 2.2 AA everywhere.

- **Contrast:** text 4.5:1; large text, control borders, icons and focus rings 3:1, in both themes.
- **Focus:** always visible, 2px `ring` with a 2px offset. Never remove outlines.
- **Keyboard:** every action works without a mouse. Tabs use arrow keys; dialogs trap focus, close on Esc and return focus to the trigger.
- **Colour is never alone:** status pills, alerts and deltas carry text or an icon.
- **Forms:** visible labels, linked hints and errors, required fields marked in text and attribute.
- **Semantics:** landmarks, one h1 per page, a skip link, table captions, `aria-sort`, live regions for toasts.
- **Motion and transparency** respect OS settings as described above.

## Logo

The official Nelsis Limited mark is supplied by Nelsis and plugs into `<Logo mark={{ light, dark }} />`. Until the file is added, the typographic lockup (NELSIS in Sora with the CLOUD descriptor in `primary`) is used alone; no stand-in symbol is drawn. Clear space: the height of the N on every side. Minimum size: 20px mark height, 96px lockup width.

## Using the code

```bash
npm install            # monorepo: packages/ui + apps/web
npm run tokens         # regenerate CSS, TS and this page's tokens from tokens/source.mjs
npm run dev            # http://localhost:3000 and /design-system
```

```css
/* app/globals.css */
@import "tailwindcss";
@import "@nelsis/ui/styles.css";
```

```tsx
import { Button, Card, Field, Input, StatusPill, Icon } from "@nelsis/ui";
import { Reveal, useGsapTimeline } from "@nelsis/ui/motion";
import { CloudSceneLazy } from "@nelsis/ui/three";
```

Wrap the app once in `ThemeProvider`, `MotionProvider` and `ToastProvider`, and inline `themeInitScript` in `<head>` to avoid a theme flash. On this page the components are `window.NelsisUI` and expect React 18 or later.

## Components

Actions: Button, IconButton. Forms: Field, Input, Textarea, Select, Checkbox, Switch. Display: Badge, StatusPill, Card, Tooltip, Avatar. Data: DataTable, StatCard, UsageMeter, ResourceCard, EmptyState. Navigation: TopNav, Sidebar, Tabs, Breadcrumbs, Pagination. Overlays: Modal, Drawer. Feedback: Alert, ToastProvider, Spinner, Skeleton, Progress. Brand: Logo, Icon. Motion: Reveal. In code only: ThemeProvider/ThemeToggle, CloudSceneLazy, useGsapTimeline.

Not built yet: combobox, date picker, dropdown menu, command palette, charts beyond sparklines, file upload. These arrive with the portal phases that need them.
