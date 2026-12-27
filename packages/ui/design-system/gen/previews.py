import os, json, textwrap
OUT = os.path.join(os.path.dirname(__file__), "..", "project", "components")

HEAD = 'var U = window.NelsisUI, h = React.createElement, useState = React.useState;\n'
def mount(expr): return f"ReactDOM.createRoot(document.getElementById('root')).render({expr});"

C = {}
def comp(name, group, height, js, readme, root_class="nc-preview", subtitle=None):
    C[name] = dict(group=group, height=height, js=js, readme=readme, root=root_class, subtitle=subtitle)

comp("Button", "Actions", 120, HEAD + mount("""h(React.Fragment, null,
  h(U.Button, null, 'Deploy server'),
  h(U.Button, { variant: 'secondary' }, 'View plans'),
  h(U.Button, { variant: 'soft' }, 'Add to cart'),
  h(U.Button, { variant: 'ghost' }, 'Cancel'),
  h(U.Button, { variant: 'danger' }, 'Terminate'),
  h(U.Button, { variant: 'link' }, 'Learn more'),
  h(U.Button, { size: 'sm' }, 'Small'),
  h(U.Button, { size: 'lg', trailingIcon: h(U.Icon, { name: 'arrowRight' }) }, 'Get started'),
  h(U.Button, { loading: true }, 'Pay invoice'),
  h(U.Button, { disabled: true }, 'Disabled'))"""), """# Button

The action control for everything from "Deploy server" to "Cancel"; one `primary` per view, for the thing the page exists to do.

## Variants
| Variant | Use for |
| --- | --- |
| `primary` | The single main action: checkout, deploy, pay. Brand plum in light, electric violet in dark. |
| `secondary` | Alternatives next to a primary: "View plans", "Back". |
| `soft` | Positive secondary actions in dense UI: "Add to cart", "Add mailbox". |
| `ghost` | Low-emphasis actions: "Cancel", toolbar actions. |
| `glass` | Actions placed over hero imagery or the 3D scene. |
| `danger` | Destructive actions, always behind a confirmation `Modal`. |
| `link` | Inline navigation that looks like text. |

## Rules
- Labels are verb-first, sentence case, 1–3 words: "Pay invoice", not "Click here to pay".
- `loading` keeps the label width (no layout jump), sets `aria-busy` and blocks double submits; use it for every request that charges money or provisions infrastructure.
- Sizes: `sm` 32px (tables, toolbars), `md` 40px (default), `lg` 48px (marketing CTAs, touch-first forms).
- Never disable a button without saying why nearby; prefer showing the validation error on submit.
- For links styled as buttons use `buttonVariants()` on an `<a>` so semantics stay correct.
""")

comp("IconButton", "Actions", 72, HEAD + mount("""h(React.Fragment, null,
  h(U.IconButton, { label: 'Reboot server', icon: h(U.Icon, { name: 'reboot' }), variant: 'secondary' }),
  h(U.IconButton, { label: 'Open console', icon: h(U.Icon, { name: 'console' }) }),
  h(U.IconButton, { label: 'Copy IP address', icon: h(U.Icon, { name: 'copy' }), size: 'icon-sm' }),
  h(U.IconButton, { label: 'Power off', icon: h(U.Icon, { name: 'power' }), variant: 'danger' }))"""), """# IconButton

A square button that shows only an icon; `label` is required and becomes its accessible name and tooltip.

- Use only for universally understood actions (copy, close, reboot, more). If people hesitate, add a text label instead.
- Pair with `Tooltip` when the action is not obvious from context.
- Hit area is 40px (`icon`) or 32px (`icon-sm`, dense tables only).
""")

comp("Field", "Forms", 230, HEAD + mount("""h('div', { style: { display: 'grid', gap: 16, maxWidth: 420, width: '100%' } },
  h(U.Field, { label: 'Hostname', hint: 'Lowercase letters, numbers and hyphens.', required: true }, h(U.Input, { placeholder: 'srv-production-01', mono: true })),
  h(U.Field, { label: 'Email', error: 'Enter an email address like name@company.com.' }, h(U.Input, { type: 'email', defaultValue: 'nur@nelsis' })))"""), """# Field

Wraps any form control with a visible label, an optional hint and an error, and wires `id`, `aria-describedby`, `aria-invalid` and `required` automatically.

- Every input sits in a `Field`. Never use placeholder text as the label.
- Hints say what is accepted; errors say how to fix it ("Enter an email address like name@company.com"), not just that it failed.
- An error replaces the hint while shown. Mark required fields with `required`; the asterisk is visual, the attribute is what assistive tech reads.
""", root_class="nc-preview-col")

comp("Input", "Forms", 200, HEAD + mount("""h('div', { style: { display: 'grid', gap: 12, maxWidth: 420, width: '100%' } },
  h(U.Input, { placeholder: 'yourbrand.com.bd', leading: h(U.Icon, { name: 'search' }), 'aria-label': 'Search domains' }),
  h(U.Input, { defaultValue: '203.0.113.42', mono: true, 'aria-label': 'IP address' }),
  h(U.Input, { size: 'sm', placeholder: 'Small', 'aria-label': 'Small input' }),
  h(U.Input, { disabled: true, value: 'Locked by your administrator', readOnly: true, 'aria-label': 'Disabled input' }))"""), """# Input

Single-line text entry with optional leading icon, trailing content and a monospace mode for infrastructure values.

- Use `mono` for IPs, hostnames, API keys, EPP/auth codes and invoice numbers.
- Choose the right `type` and `autoComplete` (`email`, `tel`, `one-time-code`) so mobile keyboards and password managers work.
- Sizes match Button heights (`sm` 32, `md` 40, `lg` 48) so inputs and buttons align in a row.
""", root_class="nc-preview-col")

comp("Textarea", "Forms", 184, HEAD + mount("""h('div', { style: { maxWidth: 480, width: '100%' } }, h(U.Field, { label: 'Describe the issue', hint: 'Include the service name and what you expected to happen.' }, h(U.Textarea, { placeholder: 'My VPS stopped responding at 14:05…', rows: 3 })))"""), """# Textarea

Multi-line text for support tickets, notes and descriptions; vertically resizable.

- Start at 4 rows; show a character count only when there is a hard limit.
""", root_class="nc-preview-col")

comp("Select", "Forms", 124, HEAD + mount("""h('div', { style: { maxWidth: 320, width: '100%' } }, h(U.Field, { label: 'Data center' }, h(U.Select, { defaultValue: 'sg' }, h('option', { value: 'sg' }, 'Singapore'), h('option', { value: 'de' }, 'Frankfurt'), h('option', { value: 'us' }, 'New York'))))"""), """# Select

A styled native `<select>`: the best keyboard, screen reader and mobile behaviour for short option lists.

- Use for up to about 15 options. Longer or searchable lists (countries, TLDs, OS templates) need a combobox (planned).
- Data-center options are examples only; real locations come from the catalog API.
""", root_class="nc-preview-col")

comp("Checkbox", "Forms", 110, HEAD + mount("""h('div', { style: { display: 'grid', gap: 14 } },
  h(U.Checkbox, { label: 'Enable WHOIS privacy', description: 'Hides your contact details where the extension supports it.', defaultChecked: true }),
  h(U.Checkbox, { label: 'I agree to the Terms of Service' }))"""), """# Checkbox

An on/off choice that takes effect when the form is submitted; also for multi-select lists and consent.

- Label the positive state ("Enable WHOIS privacy"), never a double negative.
- For settings that apply immediately, use `Switch`.
""", root_class="nc-preview-col")

comp("Switch", "Forms", 130, HEAD + """function Demo() { var a = useState(true), b = useState(false);
  return h('div', { style: { display: 'grid', gap: 16, maxWidth: 440, width: '100%' } },
    h(U.Switch, { label: 'Auto-renew', description: 'Renews from your wallet 7 days before the due date.', checked: a[0], onCheckedChange: a[1] }),
    h(U.Switch, { label: 'Two-factor authentication', checked: b[0], onCheckedChange: b[1] })); }
""" + mount("h(Demo)"), """# Switch

A toggle for settings that apply the moment it is flipped (auto-renew, MFA, notifications); exposes `role="switch"`.

- Never put a Switch in a form that still needs Save: people expect it to apply instantly.
- If turning it off has consequences (auto-renew off can let a domain expire), confirm or explain in the description.
""", root_class="nc-preview-col")

comp("Badge", "Display", 64, HEAD + mount("""h(React.Fragment, null,
  h(U.Badge, null, '8 services'), h(U.Badge, { tone: 'primary' }, 'Popular'), h(U.Badge, { tone: 'success', dot: true }, 'Online'),
  h(U.Badge, { tone: 'warning' }, 'Due soon'), h(U.Badge, { tone: 'danger' }, '1 overdue'), h(U.Badge, { tone: 'info' }, 'Beta'), h(U.Badge, { tone: 'outline' }, '.com.bd'))"""), """# Badge

A short label (1–2 words or a count) attached to a heading, nav item or card; tone carries meaning, never decoration.

- `primary` marks a recommendation (one "Popular" plan per pricing table).
- For lifecycle states use `StatusPill`, which maps each state to the right tone and label.
""")

comp("StatusPill", "Display", 96, HEAD + mount("""h(React.Fragment, null, ['active','pending','provisioning','suspended','terminated','failed','paid','unpaid','overdue','refunded','expiring','expired'].map(function (s) { return h(U.StatusPill, { key: s, status: s }); }))"""), """# StatusPill

Shows a lifecycle state from the Phase 00 architecture (service, order, invoice, domain) with a fixed tone and label.

- States are text plus colour, never colour alone. Live states (`active`, `provisioning`) pulse gently; the pulse stops under reduced motion.
- Map backend enum values directly to `status`; do not invent new labels in screens.
""")

comp("Card", "Display", 300, HEAD + mount("""h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: 16, width: '100%' } },
  h(U.Card, null, h(U.CardHeader, { eyebrow: 'VPS', title: 'Starter', description: '2 vCPU · 4 GB RAM · 80 GB NVMe' }), h(U.CardFooter, null, h(U.Button, { variant: 'secondary', fullWidth: true }, 'Choose Starter'))),
  h(U.Card, { variant: 'featured' }, h(U.CardHeader, { eyebrow: 'VPS', title: 'Pro', description: '4 vCPU · 8 GB RAM · 160 GB NVMe', action: h(U.Badge, { tone: 'primary' }, 'Popular') }), h(U.CardFooter, null, h(U.Button, { fullWidth: true }, 'Choose Pro'))),
  h(U.Card, { variant: 'glass' }, h(U.CardHeader, { eyebrow: 'Glass', title: 'Business', description: 'Over imagery and the 3D scene' })))"""), """# Card

The container for a unit of content: a plan, a service, a form section. Variants: `default`, `featured`, `glass`, `sunken`, `outline`.

- `featured` (glow + primary border) appears once per view: the recommended plan.
- `glass` is for content floating over the hero, gridlines or 3D scene; on flat backgrounds use `default`. Glass falls back to a solid surface when blur is unavailable or transparency is reduced.
- `interactive` adds hover lift for whole-card links; put one real link inside and stretch it, never nest buttons in a clickable card.
- Compose with `CardHeader`, `CardBody`, `CardFooter`; padding is `md` (20/24px).
""", root_class="nc-preview-col")

comp("DataTable", "Data", 300, HEAD + """var rows = [
  { id: 'INV-2026-00184', svc: 'VPS Pro · annual', amt: 28800, st: 'unpaid' },
  { id: 'INV-2026-00171', svc: 'Business Hosting', amt: 6500, st: 'paid' },
  { id: 'INV-2026-00166', svc: 'GPU A-Series · monthly', amt: 50400, st: 'overdue' },
  { id: 'INV-2026-00152', svc: 'Domain renewal', amt: 1450, st: 'paid' }];
var cols = [
  { key: 'id', header: 'Invoice', cell: function (r) { return h('span', { className: 'type-mono-sm' }, r.id); }, sortValue: function (r) { return r.id; } },
  { key: 'svc', header: 'Service', cell: function (r) { return r.svc; }, hideBelow: 'sm' },
  { key: 'amt', header: 'Amount', align: 'right', cell: function (r) { return U.formatMoney(r.amt, 'BDT', { decimals: 0 }); }, sortValue: function (r) { return r.amt; } },
  { key: 'st', header: 'Status', cell: function (r) { return h(U.StatusPill, { status: r.st }); } }];
""" + mount("h('div', { style: { width: '100%' } }, h(U.DataTable, { caption: 'Recent invoices', showCaption: true, columns: cols, rows: rows, rowKey: function (r) { return r.id; } }))"), """# DataTable

A typed table for invoices, services, domains and admin lists: sortable columns, responsive column hiding, sticky header, loading and empty states.

- Always pass a `caption` (shown or screen-reader only). Sortable headers set `aria-sort`.
- Right-align numbers and money; format money with `formatMoney` (lakh grouping for BDT). Use `type-mono-sm` for IDs.
- Hide low-priority columns with `hideBelow` rather than horizontal scrolling where possible.
- `loading` renders skeleton rows; `empty` should say what will appear and how to get it.
- Pair with `Pagination` for server-side paging; the table itself does not page.
""", root_class="nc-preview-col")

comp("StatCard", "Data", 184, HEAD + mount("""h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 16, width: '100%' } },
  h(U.StatCard, { label: 'Active services', value: '12', delta: '+2', hint: 'this month', icon: h(U.Icon, { name: 'services' }), trend: [6,7,7,8,9,10,10,12] }),
  h(U.StatCard, { label: 'Wallet balance', value: U.formatMoney(4200, 'BDT', { decimals: 0 }), hint: 'covers 7 days', icon: h(U.Icon, { name: 'wallet' }) }),
  h(U.StatCard, { label: 'Open tickets', value: '1', delta: '-3', deltaTone: 'good', hint: 'vs last week', icon: h(U.Icon, { name: 'support' }) }))"""), """# StatCard

A KPI tile: label, big number, optional delta, context and sparkline.

- Delta colour follows its sign unless `deltaTone` says otherwise (fewer tickets is good, so `-3` with `deltaTone="good"`; spend going up is `neutral`).
- Keep 3–4 per row on desktop; values use the display face with tabular figures.
""", root_class="nc-preview-col")

comp("UsageMeter", "Data", 170, HEAD + mount("""h('div', { style: { display: 'grid', gap: 16, maxWidth: 440, width: '100%' } },
  h(U.UsageMeter, { label: 'Disk', used: 41.2, total: 50, unit: 'GB' }),
  h(U.UsageMeter, { label: 'Bandwidth', used: 480, total: 1000, unit: 'GB' }),
  h(U.UsageMeter, { label: 'Inodes', used: 296000, total: 300000, unit: 'files' }))"""), """# UsageMeter

A quota bar (disk, bandwidth, inodes, mailbox storage) that turns warning at 80% and danger at 95% by default; exposes `role="meter"` with a readable value text.

- Show the absolute numbers, not only the bar. Offer an upgrade action near any meter in warning or danger.
""", root_class="nc-preview-col")

comp("ResourceCard", "Data", 280, HEAD + mount("""h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(260px, 1fr))', gap: 16, width: '100%' } },
  h(U.ResourceCard, { icon: h(U.Icon, { name: 'vps' }), name: 'srv-sg-01', kind: 'VPS Pro · Singapore', status: 'active',
    meta: [{ label: 'IPv4', value: '203.0.113.42', mono: true }, { label: 'OS', value: 'Ubuntu 24.04' }, { label: 'Renews', value: '28 Dec 2026' }, { label: 'Plan', value: '4 vCPU · 8 GB' }],
    actions: h(React.Fragment, null, h(U.Button, { size: 'sm', variant: 'secondary' }, 'Console'), h(U.Button, { size: 'sm', variant: 'ghost' }, 'Reboot')) }),
  h(U.ResourceCard, { icon: h(U.Icon, { name: 'gpu' }), name: 'gpu-train-02', kind: 'GPU server · custom build', status: 'provisioning',
    meta: [{ label: 'IPv4', value: 'Assigning…' }, { label: 'Order', value: 'ORD-2026-0091', mono: true }], footer: h(U.Progress, { label: 'Provisioning', value: 42, showValue: true }) }))"""), """# ResourceCard

One purchased service (VPS, hosting account, domain, mailbox) with its status, key facts and quick actions.

- Show at most four meta facts; infrastructure values (`mono`) are IPs, hostnames, order IDs.
- Only offer actions the provider adapter declares as supported (capability flags from the API); hide the rest rather than disabling them.
- Pass `href` to make the whole card open the service page; actions stay independently clickable.
""", root_class="nc-preview-col")

comp("EmptyState", "Data", 230, HEAD + mount("""h('div', { style: { width: '100%' } }, h(U.EmptyState, { icon: h(U.Icon, { name: 'domain' }), title: 'No domains yet', description: 'Search for a name and register it in under a minute.', action: h(U.Button, null, 'Find a domain') }))"""), """# EmptyState

What a list shows before it has items: an icon, what will appear here, and the one action that fills it.

- Write the title as a fact ("No domains yet"), the description as the benefit, and the action as a verb.
""", root_class="nc-preview-col")

comp("Tabs", "Navigation", 150, HEAD + mount("""h('div', { style: { width: '100%' } }, h(U.Tabs, { label: 'Server views', items: [
  { id: 'o', label: 'Overview', content: h('p', { className: 'type-body-md text-ink-muted' }, 'CPU, memory and network at a glance.') },
  { id: 'n', label: 'Network', content: h('p', { className: 'type-body-md text-ink-muted' }, 'IP addresses, reverse DNS and firewall rules.') },
  { id: 'b', label: 'Backups', badge: h(U.Badge, { tone: 'info' }, '3'), content: h('p', { className: 'type-body-md text-ink-muted' }, 'Daily snapshots, kept for 7 days.') }] }))"""), """# Tabs

Switches between views of the same object (a server's Overview, Network, Backups) without leaving the page; follows the WAI-ARIA tabs pattern with arrow-key navigation.

- `underline` for page-level views, `pill` for small toggles (Monthly / Yearly).
- If the views are separate pages with their own URLs, use links in a nav instead.
""", root_class="nc-preview-col")

comp("Breadcrumbs", "Navigation", 64, HEAD + mount("""h(U.Breadcrumbs, { items: [{ label: 'Services', href: '#' }, { label: 'Cloud servers', href: '#' }, { label: 'srv-sg-01' }] })"""), """# Breadcrumbs

Shows where a page sits in the portal hierarchy; the last item is the current page and is not a link.

- Use from the second level down (Services › Cloud servers › srv-sg-01). Not on the dashboard or marketing pages.
""")

comp("Sidebar", "Navigation", 420, HEAD + mount("""h('div', { style: { height: 388, display: 'flex' } }, h(U.Sidebar, { activeHref: '/services', header: h(U.Logo, { size: 'sm' }),
  sections: [
    { items: [{ label: 'Dashboard', href: '/dashboard', icon: h(U.Icon, { name: 'dashboard' }) }, { label: 'Services', href: '/services', icon: h(U.Icon, { name: 'services' }), badge: h(U.Badge, null, '8') }, { label: 'Domains', href: '/domains', icon: h(U.Icon, { name: 'domain' }) }] },
    { title: 'Account', items: [{ label: 'Billing', href: '/billing', icon: h(U.Icon, { name: 'billing' }), badge: h(U.Badge, { tone: 'danger' }, '1') }, { label: 'Support', href: '/support', icon: h(U.Icon, { name: 'support' }) }, { label: 'Settings', href: '/settings', icon: h(U.Icon, { name: 'settings' }) }] }],
  footer: h('div', { style: { display: 'flex', alignItems: 'center', gap: 12, padding: '0 8px' } }, h(U.Avatar, { name: 'Nur Uddin', size: 'sm' }), h('span', { className: 'type-label text-ink' }, 'Nelsis Limited')) }))""", ), """# Sidebar

Primary navigation for the customer portal and admin: grouped links with icons, counts, a header and a footer slot.

- Visible from `lg` (1024px); below that, render the same `sections` inside a `Drawer` opened from the top bar.
- Group by task (Services, Account); at most 7 items per group. The active item sets `aria-current="page"`.
- Pass `renderLink` to use the Next.js `Link` component.
""", root_class="nc-preview-col")

comp("TopNav", "Navigation", 120, HEAD + mount("""h('div', { style: { width: '100%' } }, h(U.TopNav, { floating: true, brand: h(U.Logo, { size: 'sm' }), links: [{ label: 'Hosting', href: '#' }, { label: 'Cloud servers', href: '#' }, { label: 'Domains', href: '#' }, { label: 'Email', href: '#' }],
  actions: h(React.Fragment, null, h(U.Button, { variant: 'ghost', size: 'sm' }, 'Sign in'), h(U.Button, { size: 'sm' }, 'Get started')) }))"""), """# TopNav

The site header: brand, primary links, actions, and a mobile menu below `md`. `floating` turns it into a glass bar for pages with a hero.

- Keep 4–6 top-level links. Put "Sign in" as ghost and one primary CTA.
- The mobile menu button exposes `aria-expanded`; the panel repeats the actions at full width.
""", root_class="nc-preview-col")

comp("Pagination", "Navigation", 64, HEAD + """function Demo() { var p = useState(3); return h(U.Pagination, { page: p[0], pageCount: 12, onPageChange: p[1] }); }
""" + mount("h(Demo)"), """# Pagination

Page controls for server-paged lists; shows first, last and the pages around the current one.

- Place bottom-right under a table. Each page button has an accessible name ("Page 3"); the current page sets `aria-current`.
""")

comp("Modal", "Overlays", 120, HEAD + """function Demo() { var a = useState(false), b = useState(false);
  return h(React.Fragment, null,
    h(U.Button, { variant: 'secondary', onClick: function () { a[1](true); } }, 'Change billing cycle'),
    h(U.Button, { variant: 'danger', onClick: function () { b[1](true); } }, 'Terminate server…'),
    h(U.Modal, { open: a[0], onOpenChange: a[1], title: 'Change billing cycle', description: 'Your next invoice will reflect the new cycle.',
      footer: h(React.Fragment, null, h(U.Button, { variant: 'ghost', onClick: function () { a[1](false); } }, 'Cancel'), h(U.Button, { onClick: function () { a[1](false); } }, 'Save changes')) },
      h(U.Field, { label: 'Cycle' }, h(U.Select, { defaultValue: 'y' }, h('option', { value: 'm' }, 'Monthly'), h('option', { value: 'y' }, 'Yearly')))),
    h(U.Modal, { open: b[0], onOpenChange: b[1], size: 'sm', dismissible: false, title: 'Terminate srv-sg-01?', description: 'All data on this server is deleted permanently. This cannot be undone.',
      footer: h(React.Fragment, null, h(U.Button, { variant: 'ghost', onClick: function () { b[1](false); } }, 'Keep server'), h(U.Button, { variant: 'danger', onClick: function () { b[1](false); } }, 'Terminate')) })); }
""" + mount("h(Demo)"), """# Modal

A blocking dialog for a short, focused task or a confirmation, built on the native `<dialog>`: focus moves in and is trapped, the page behind is inert, Esc closes, and focus returns to the trigger.

- Title states the decision ("Terminate srv-sg-01?"); the description states the consequence.
- Destructive confirmations: `dismissible={false}`, the safe action on the left as ghost, the destructive action on the right as `danger`, both labelled with verbs.
- Keep it to one task. Anything with more than ~5 fields or that people compare against the page belongs in a `Drawer` or its own page.
- On phones the footer stacks with the primary action on top.
""")

comp("Drawer", "Overlays", 100, HEAD + """function Demo() { var a = useState(false);
  return h(React.Fragment, null, h(U.Button, { variant: 'secondary', onClick: function () { a[1](true); } }, 'Open order summary'),
    h(U.Drawer, { open: a[0], onOpenChange: a[1], title: 'Order summary', description: 'VPS Pro · Singapore', footer: h(U.Button, { onClick: function () { a[1](false); } }, 'Checkout') },
      h('p', { className: 'type-body-md text-ink-muted' }, 'Line items, coupon and totals go here.'))); }
""" + mount("h(Demo)"), """# Drawer

A side panel for detail and secondary tasks that keep the page in context: cart summary, ticket thread, service settings, the mobile navigation.

- Opens from the right (left for navigation). Same focus and Esc behaviour as `Modal`; clicking the backdrop closes it.
- Widths `sm` 360, `md` 480, `lg` 640; full width on phones.
""")

comp("Alert", "Feedback", 250, HEAD + mount("""h('div', { style: { display: 'grid', gap: 12, width: '100%' } },
  h(U.Alert, { tone: 'info', title: 'Provisioning in progress' }, 'Your VPS will be ready in about a minute.'),
  h(U.Alert, { tone: 'warning', title: 'Domain expiring in 7 days', action: h(U.Button, { size: 'sm', variant: 'secondary' }, 'Renew now') }, 'example.com expires on 26 Dec 2026.'),
  h(U.Alert, { tone: 'danger', title: 'Service suspended', action: h(U.Button, { size: 'sm' }, 'Pay invoice') }, 'srv-sg-02 is suspended for an overdue invoice.'))"""), """# Alert

An inline, persistent message tied to a page or section (overdue invoice, failed provisioning, maintenance). Warning and danger use `role="alert"`; info and success use `role="status"`.

- Title is the fact, body is the detail, action is the fix. One alert per issue; do not stack more than two on a page.
- Use a toast instead for confirmation of something the person just did.
""", root_class="nc-preview-col")

comp("ToastProvider", "Feedback", 240, HEAD + """function Demo() { var t = U.useToast();
  return h('div', { style: { display: 'flex', gap: 12, flexWrap: 'wrap' } },
    h(U.Button, { variant: 'secondary', onClick: function () { t.toast({ tone: 'success', title: 'Server rebooted', description: 'srv-sg-01 is back online.' }); } }, 'Success toast'),
    h(U.Button, { variant: 'secondary', onClick: function () { t.toast({ tone: 'danger', title: 'Payment failed', description: 'Your card was declined. Try another method.' }); } }, 'Error toast')); }
""" + mount("h(U.ToastProvider, null, h(Demo))"), """# ToastProvider

Hosts toast notifications; wrap the app once and call `useToast().toast({ tone, title, description, action })`.

- Toasts confirm what the person just did ("Server rebooted"). They are announced through a polite live region.
- Success and info auto-dismiss after 5s; errors stay until dismissed. At most 4 on screen.
- Never put the only path to an action in a toast; it can disappear before people reach it.
""", root_class="nc-preview-col")

comp("Tooltip", "Display", 90, HEAD + mount("""h('div', { style: { paddingTop: 28 } }, h(U.Tooltip, { content: 'Copy IP address' }, h(U.IconButton, { label: 'Copy IP address', icon: h(U.Icon, { name: 'copy' }), variant: 'secondary' })))"""), """# Tooltip

A short text hint on hover and keyboard focus, linked with `aria-describedby`.

- Plain text only, under ~60 characters. Never put essential information or interactive content in a tooltip (it is unreachable on touch).
""")

comp("Spinner", "Feedback", 64, HEAD + mount("""h('div', { className: 'text-primary', style: { display: 'flex', gap: 20, alignItems: 'center' } }, h(U.Spinner, { size: 'sm', label: 'Loading' }), h(U.Spinner, { label: 'Loading' }), h(U.Spinner, { size: 'lg', label: 'Loading' }))"""), """# Spinner

An indeterminate indicator for short waits (under ~3s) inside buttons or small regions; inherits text colour.

- For page or card loading use `Skeleton`; for known durations use `Progress`. Give it a `label` unless a parent already announces the wait.
""")

comp("Skeleton", "Feedback", 130, HEAD + mount("""h('div', { style: { display: 'flex', gap: 12, alignItems: 'center', width: '100%', maxWidth: 420 } }, h(U.Skeleton, { shape: 'circle', className: 'size-10' }), h('div', { style: { flex: 1, display: 'grid', gap: 8 } }, h(U.Skeleton, { shape: 'text', className: 'w-full' }), h(U.Skeleton, { shape: 'text', className: 'w-3/5' }), h(U.Skeleton, { className: 'h-16 w-full' })))"""), """# Skeleton

Grey placeholders shaped like the content that is loading, so the layout does not jump when data arrives.

- Match the real layout's sizes. Use `SkeletonText` for paragraphs and `LoadingRegion` to announce loading once to screen readers.
- The shimmer stops under reduced motion.
""")

comp("Progress", "Feedback", 120, HEAD + mount("""h('div', { style: { display: 'grid', gap: 16, maxWidth: 420, width: '100%' } }, h(U.Progress, { label: 'Provisioning', value: 64, showValue: true }), h(U.Progress, { label: 'Migrating mailboxes', tone: 'accent' }))"""), """# Progress

A determinate or indeterminate bar for multi-step work: provisioning, migrations, uploads.

- Pass `value` when the backend reports steps; omit it for unknown duration. Always label what is progressing.
""", root_class="nc-preview-col")

comp("Avatar", "Display", 72, HEAD + mount("""h(React.Fragment, null, h(U.Avatar, { name: 'Nur Uddin', size: 'sm' }), h(U.Avatar, { name: 'Nelsis Limited' }), h(U.Avatar, { name: 'Support Team', size: 'lg' }))"""), """# Avatar

A person or organisation shown as a photo or, without one, as initials on `primary-soft`.

- Always pass `name`; it is the accessible label and the source of the initials.
""")

comp("Logo", "Brand", 150, HEAD + mount("""h('div', { style: { display: 'flex', gap: 32, alignItems: 'center', flexWrap: 'wrap' } }, h(U.Logo, { size: 'sm' }), h(U.Logo, null), h(U.Logo, { size: 'lg' }), h(U.Logo, { size: 'md', product: '' }))"""), """# Logo

The NELSIS CLOUD lockup. Pass the official Nelsis Limited mark via `mark={{ light, dark }}`; until the file is supplied, the typographic lockup renders on its own, with no stand-in symbol.

- Clear space: the height of the N on every side. Minimum: 20px mark height, 96px lockup width.
- Never recolour, stretch, add effects, or place it on busy imagery without a glass or solid backing.
- `variant="mark"` for favicons and tight spaces once the mark exists; `product` changes the descriptor ("Cloud").
""")

comp("Icon", "Brand", 150, HEAD + mount("""h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(84px, 1fr))', gap: 8, width: '100%' } },
  ['hosting','vps','vds','dedicated','gpu','cloud','domain','email','ssl','backup','cdn','storage','dashboard','billing','wallet','support','security','apiKey','power','reboot','console','search','copy','check'].map(function (n) {
    return h('div', { key: n, style: { display: 'flex', flexDirection: 'column', alignItems: 'center', gap: 6, padding: '10px 4px' }, className: 'rounded-md border border-line bg-surface' }, h(U.Icon, { name: n, size: 'xl', className: 'text-ink' }), h('span', { className: 'type-mono-sm text-ink-subtle' }, n)); }))"""), """# Icon

Renders an icon from the NELSIS registry by name: Lucide on a 24px grid with 1.75 stroke, plus four NELSIS glyphs drawn to the same grid (`gpu`, `vds`, `dedicated`, `cloud`).

- Use registry names (`hosting`, `vps`, `billing`), never import icons ad hoc, so product icons stay consistent and can be swapped in one place.
- Sizes: `xs` 14, `sm` 16, `md` 18 (default in UI), `lg` 20, `xl` 24. Stroke thickens to 2 at 16px and below.
- Decorative by default (`aria-hidden`); pass `label` when the icon stands alone and carries meaning.
""", root_class="nc-preview-col")

comp("Reveal", "Motion", 150, HEAD + mount("""h('div', { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(120px, 1fr))', gap: 12, width: '100%' } }, ['fadeIn','fadeUp','scaleIn','slideInRight','blurIn'].map(function (p, i) {
  return h(U.Reveal, { key: p, preset: p, delay: i * 0.08 }, h(U.Card, { variant: 'sunken', padding: 'sm' }, h('span', { className: 'type-mono-sm text-ink-subtle' }, p))); }))"""), """# Reveal

Animates content once as it scrolls into view using a named preset (`fadeIn`, `fadeUp`, `scaleIn`, `slideInRight`, `blurIn`). With reduced motion on, content renders in place with no animation.

- Use on marketing sections and the first paint of dashboards, not on every element. `Stagger` + `StaggerItem` for lists; `CountUp` for headline numbers.
- Wrap the app in `MotionProvider` once so every motion component honours the OS setting.
""", root_class="nc-preview-col")

for name, c in C.items():
    d = os.path.join(OUT, name); os.makedirs(d, exist_ok=True)
    sub = f' subtitle="{c["subtitle"]}"' if c["subtitle"] else ""
    html = f'''<!-- @dsCard group="{c["group"]}" height={c["height"]}{sub} -->
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>{name} — preview</title></head>
<body>
<div id="root" class="{c["root"]}"></div>
<script>
{c["js"]}
</script>
</body>
</html>
'''
    assert "</script" not in c["js"]
    open(os.path.join(d, "preview.html"), "w").write(html)
    open(os.path.join(d, "README.md"), "w").write(c["readme"].lstrip())
print(len(C), "components written")
