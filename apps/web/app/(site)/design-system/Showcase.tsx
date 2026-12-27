"use client";
import * as React from "react";
import {
  Alert, Avatar, Badge, Breadcrumbs, Button, Card, CardBody, CardFooter, CardHeader, Checkbox, DataTable, Drawer, EmptyState,
  Field, Icon, IconButton, Input, Logo, Modal, Pagination, Progress, ResourceCard, Select, Sidebar, Skeleton, SkeletonText,
  Sparkline, Spinner, StatCard, StatusPill, Switch, Tabs, Textarea, Tooltip, UsageMeter, icons, useToast, color, breakpoints,
  formatMoney, type Column, type IconName, type ServiceStatus,
} from "@nelsis/ui";
import { Reveal, Stagger, StaggerItem, CountUp, presets, duration } from "@nelsis/ui/motion";

/* ---------- layout helpers ---------- */

const sections = [
  ["brand", "Brand"], ["color", "Color"], ["type", "Typography"], ["space", "Spacing & grid"], ["buttons", "Buttons"],
  ["inputs", "Inputs"], ["cards", "Cards"], ["tables", "Tables"], ["nav", "Navigation"], ["overlays", "Modals & drawers"],
  ["feedback", "Notifications"], ["loading", "Loading"], ["dashboard", "Dashboard"], ["icons", "Icons"], ["motion", "Motion"],
  ["responsive", "Breakpoints"], ["a11y", "Accessibility"],
] as const;

function Section({ id, title, lead, children }: { id: string; title: string; lead: string; children: React.ReactNode }) {
  return (
    <section id={id} aria-labelledby={`${id}-h`} className="scroll-mt-24 border-t border-line py-14 first:border-0 first:pt-0">
      <div className="mb-8 flex max-w-[680px] flex-col gap-2">
        <h2 id={`${id}-h`} className="type-heading-xl text-ink">{title}</h2>
        <p className="type-body-md text-ink-muted">{lead}</p>
      </div>
      {children}
    </section>
  );
}

function Demo({ label, children, className }: { label?: string; children: React.ReactNode; className?: string }) {
  return (
    <div className="flex flex-col gap-2">
      {label ? <p className="type-overline text-ink-subtle">{label}</p> : null}
      <div className={`rounded-lg border border-line bg-canvas-subtle p-5 ${className ?? ""}`}>{children}</div>
    </div>
  );
}

/* ---------- sample data ---------- */

type Invoice = { id: string; service: string; amount: number; currency: "BDT" | "USD"; due: string; status: ServiceStatus };
const invoices: Invoice[] = [
  { id: "INV-2026-00184", service: "VPS Pro 4 vCPU · annual", amount: 28800, currency: "BDT", due: "2026-12-28", status: "unpaid" },
  { id: "INV-2026-00171", service: "Business Hosting · nelsis.com.bd", amount: 6500, currency: "BDT", due: "2026-12-02", status: "paid" },
  { id: "INV-2026-00166", service: "GPU A-Series · monthly", amount: 420, currency: "USD", due: "2026-11-30", status: "overdue" },
  { id: "INV-2026-00152", service: "Domain renewal · example.com", amount: 1450, currency: "BDT", due: "2026-11-18", status: "paid" },
  { id: "INV-2026-00140", service: "Business Email · 10 mailboxes", amount: 3000, currency: "BDT", due: "2026-11-10", status: "refunded" },
];
const money = (n: number, c: "BDT" | "USD") => formatMoney(n, c, { decimals: 0 });
const invoiceCols: Column<Invoice>[] = [
  { key: "id", header: "Invoice", cell: (r) => <span className="type-mono-sm">{r.id}</span>, sortValue: (r) => r.id },
  { key: "service", header: "Service", cell: (r) => r.service, hideBelow: "md" },
  { key: "due", header: "Due", cell: (r) => r.due, sortValue: (r) => r.due, hideBelow: "sm" },
  { key: "amount", header: "Amount", cell: (r) => <span className="tabular-nums">{money(r.amount, r.currency)}</span>, align: "right", sortValue: (r) => r.amount },
  { key: "status", header: "Status", cell: (r) => <StatusPill status={r.status} /> },
];

/* ---------- page ---------- */

export function Showcase() {
  const { toast } = useToast();
  const [modal, setModal] = React.useState(false);
  const [confirm, setConfirm] = React.useState(false);
  const [drawer, setDrawer] = React.useState(false);
  const [autoRenew, setAutoRenew] = React.useState(true);
  const [mfa, setMfa] = React.useState(false);
  const [page, setPage] = React.useState(3);
  const [loading, setLoading] = React.useState(false);
  const [motionKey, setMotionKey] = React.useState(0);

  return (
    <div className="mx-auto grid max-w-[1320px] gap-10 px-4 pb-24 pt-10 lg:grid-cols-[200px_1fr]">
      <nav aria-label="Design system sections" className="hidden lg:block">
        <ul className="sticky top-24 flex flex-col gap-0.5">
          {sections.map(([id, label]) => (
            <li key={id}><a href={`#${id}`} className="type-label block rounded-sm px-3 py-1.5 text-ink-muted hover:bg-surface-sunken hover:text-ink">{label}</a></li>
          ))}
        </ul>
      </nav>

      <div className="min-w-0">
        <header className="relative mb-14 overflow-hidden rounded-2xl border border-line bg-canvas-subtle px-6 py-12 md:px-10">
          <div className="nc-gridlines absolute inset-0" aria-hidden="true" />
          <div className="relative flex flex-col gap-4">
            <Badge tone="primary" className="self-start">Phase 01 · v0.1</Badge>
            <h1 className="type-display-lg md:type-display-xl text-ink">NELSIS CLOUD design system</h1>
            <p className="type-body-lg max-w-[620px] text-ink-muted">Tokens, components, motion and icons for the public site, customer portal and admin. Every example below is the real component from <code className="type-mono-sm rounded-xs bg-surface-sunken px-1.5 py-0.5">@nelsis/ui</code>; switch theme in the header to see both modes.</p>
          </div>
        </header>

        <Section id="brand" title="Brand" lead="Logo violet #6927EE (measured from the official logo) anchors the identity, with the wordmark plum #311646; midnight navy and electric violet extend it into a dark, cinematic register. The official lockup is supplied as light and dark images (<Logo image={…}>); the typographic lockup remains as the fallback.">
          <div className="grid gap-4 md:grid-cols-3">
            <Demo label="Lockup · light canvas" className="grid h-36 place-items-center bg-white"><div data-theme="light"><Logo size="lg" /></div></Demo>
            <Demo label="Lockup · midnight" className="grid h-36 place-items-center !bg-navy-950"><div data-theme="dark"><Logo size="lg" /></div></Demo>
            <Demo label="On glass" className="relative grid h-36 place-items-center overflow-hidden">
              <div className="absolute inset-0 nc-gridlines" aria-hidden="true" />
              <div className="nc-glass relative rounded-xl px-6 py-4"><Logo size="md" /></div>
            </Demo>
          </div>
          <ul className="mt-6 grid gap-3 type-body-sm text-ink-muted md:grid-cols-3">
            <li><strong className="text-ink">Clear space:</strong> at least the height of the N on every side.</li>
            <li><strong className="text-ink">Minimum size:</strong> 20px mark height, 96px lockup width.</li>
            <li><strong className="text-ink">Never:</strong> recolour, stretch, add effects, or set on busy imagery without a backing.</li>
          </ul>
        </Section>

        <Section id="color" title="Color" lead="Components use semantic tokens only; each has a light and a dark value. Every text pair is checked at build time against WCAG 2.2 AA (4.5:1 text, 3:1 borders and focus).">
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
            {(Object.keys(color.light) as (keyof typeof color.light)[]).filter((k) => !k.startsWith("chart")).map((k) => (
              <div key={k} className="overflow-hidden rounded-lg border border-line bg-surface">
                <div className="h-14 border-b border-line" style={{ background: `var(--${k})` }} />
                <div className="flex flex-col gap-0.5 p-3">
                  <span className="type-label text-ink">{k}</span>
                  <span className="type-mono-sm text-ink-subtle">{color.light[k]} · {color.dark[k]}</span>
                </div>
              </div>
            ))}
          </div>
        </Section>

        <Section id="type" title="Typography" lead="Sora for display, Geist for interface text, Geist Mono for infrastructure data (IPs, hostnames, keys). Hind Siliguri is in every stack so Bangla renders in the same weight and rhythm.">
          <div className="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface">
            {([
              ["display-xl", "Beyond hosting."], ["display-lg", "Complete cloud infrastructure"], ["heading-xl", "Your services"],
              ["heading-lg", "Billing overview"], ["heading-md", "VPS Pro · Singapore"], ["heading-sm", "Network"],
              ["body-lg", "Deploy a server in under a minute and pay in BDT."], ["body-md", "Auto-renew is on. We'll charge your wallet 7 days before the due date."],
              ["body-sm", "Last synced 2 minutes ago"], ["label", "Hostname"], ["overline", "Active services"], ["mono-md", "203.0.113.42 · srv-sg-01.nelsis.cloud"],
            ] as const).map(([s, sample]) => (
              <div key={s} className="grid gap-2 p-4 md:grid-cols-[160px_1fr] md:items-baseline">
                <span className="type-mono-sm text-ink-subtle">type-{s}</span>
                <span className={`type-${s} text-ink truncate`}>{sample}</span>
              </div>
            ))}
            <div className="grid gap-2 p-4 md:grid-cols-[160px_1fr] md:items-baseline">
              <span className="type-mono-sm text-ink-subtle">Bangla · body-lg</span>
              <span lang="bn" className="type-body-lg text-ink">আপনার সার্ভার এক মিনিটেই চালু করুন</span>
            </div>
          </div>
        </Section>

        <Section id="space" title="Spacing & grid" lead="4px base unit. Layouts use a 12-column grid, 16px gutters on mobile and 24px from md, with a 1200px max content width (1320px for data-dense admin screens).">
          <div className="grid gap-6 lg:grid-cols-2">
            <Demo label="Spacing scale">
              <div className="flex flex-col gap-2">
                {[["space-1", 4], ["space-2", 8], ["space-3", 12], ["space-4", 16], ["space-6", 24], ["space-8", 32], ["space-12", 48], ["space-16", 64], ["space-24", 96]].map(([n, v]) => (
                  <div key={n} className="flex items-center gap-3">
                    <span className="type-mono-sm w-20 text-ink-subtle">{n}</span>
                    <span className="h-3 rounded-xs bg-primary" style={{ width: Number(v) * 2 }} />
                    <span className="type-mono-sm text-ink-muted">{v}px</span>
                  </div>
                ))}
              </div>
            </Demo>
            <Demo label="Radius">
              <div className="grid grid-cols-4 gap-3">
                {["xs", "sm", "md", "lg", "xl", "2xl", "full"].map((r) => (
                  <div key={r} className="flex flex-col items-center gap-2">
                    <div className="size-14 border border-primary bg-primary-soft" style={{ borderRadius: `var(--radius-${r})` }} />
                    <span className="type-mono-sm text-ink-subtle">{r}</span>
                  </div>
                ))}
              </div>
            </Demo>
            <div className="lg:col-span-2">
              <Demo label="12-column grid">
                <div className="grid grid-cols-12 gap-4 md:gap-6">
                  {Array.from({ length: 12 }, (_, i) => <div key={i} className="h-16 rounded-sm bg-primary-soft" />)}
                </div>
              </Demo>
            </div>
          </div>
        </Section>

        <Section id="buttons" title="Buttons" lead="One primary action per view. Loading keeps the label width so layouts do not jump. Icon-only buttons require a label for screen readers.">
          <div className="grid gap-4">
            <Demo label="Variants"><div className="flex flex-wrap items-center gap-3">
              <Button>Deploy server</Button><Button variant="secondary">View plans</Button><Button variant="soft">Add to cart</Button>
              <Button variant="ghost">Cancel</Button><Button variant="glass">Explore</Button><Button variant="danger">Terminate</Button><Button variant="link">Learn more</Button>
            </div></Demo>
            <Demo label="Sizes, icons, states"><div className="flex flex-wrap items-center gap-3">
              <Button size="sm">Small</Button><Button>Medium</Button><Button size="lg" trailingIcon={<Icon name="arrowRight" />}>Get started</Button>
              <Button leadingIcon={<Icon name="add" />} variant="secondary">New service</Button>
              <Button loading={loading} onClick={() => { setLoading(true); setTimeout(() => setLoading(false), 1800); }}>Pay invoice</Button>
              <Button disabled>Disabled</Button>
              <IconButton label="Reboot server" icon={<Icon name="reboot" />} variant="secondary" />
              <Tooltip content="Copy IP address"><IconButton label="Copy IP address" icon={<Icon name="copy" />} /></Tooltip>
            </div></Demo>
          </div>
        </Section>

        <Section id="inputs" title="Inputs" lead="Labels are always visible. Hints and errors are linked to the control automatically by Field, and errors state what to do, not only what went wrong.">
          <div className="grid gap-6 lg:grid-cols-2">
            <Demo><div className="flex flex-col gap-5">
              <Field label="Hostname" hint="Lowercase letters, numbers and hyphens." required><Input placeholder="srv-production-01" mono /></Field>
              <Field label="Email" error="Enter an email address like name@company.com."><Input type="email" defaultValue="nur@nelsis" /></Field>
              <Field label="Search domains"><Input leading={<Icon name="search" />} placeholder="yourbrand.com.bd" /></Field>
              <Field label="Data center"><Select defaultValue="sg"><option value="sg">Singapore</option><option value="de">Frankfurt</option><option value="us">New York</option></Select></Field>
            </div></Demo>
            <Demo><div className="flex flex-col gap-5">
              <Field label="Describe the issue" hint="Include the service name and what you expected to happen."><Textarea placeholder="My VPS stopped responding at 14:05…" /></Field>
              <Checkbox label="Enable WHOIS privacy" description="Hides your contact details where the extension supports it." defaultChecked />
              <Switch label="Auto-renew" description="Renews from your wallet 7 days before the due date." checked={autoRenew} onCheckedChange={setAutoRenew} />
              <Switch label="Two-factor authentication" checked={mfa} onCheckedChange={setMfa} />
              <Field label="Disabled"><Input disabled value="Locked by your administrator" readOnly /></Field>
            </div></Demo>
          </div>
        </Section>

        <Section id="cards" title="Cards" lead="Default for content, glass for hero and floating UI, featured for the one recommended plan, sunken for secondary info.">
          <div className="grid gap-4 md:grid-cols-3">
            <Card><CardHeader eyebrow="VPS" title="Starter" description="2 vCPU · 4 GB RAM · 80 GB NVMe" />
              <CardBody><p className="font-display text-[32px] font-semibold leading-9 text-ink">৳1,450<span className="type-body-sm text-ink-muted">/month</span></p></CardBody>
              <CardFooter><Button variant="secondary" fullWidth>Choose Starter</Button></CardFooter></Card>
            <Card variant="featured"><CardHeader eyebrow="VPS" title="Pro" description="4 vCPU · 8 GB RAM · 160 GB NVMe" action={<Badge tone="primary">Popular</Badge>} />
              <CardBody><p className="font-display text-[32px] font-semibold leading-9 text-ink">৳2,400<span className="type-body-sm text-ink-muted">/month</span></p></CardBody>
              <CardFooter><Button fullWidth>Choose Pro</Button></CardFooter></Card>
            <div className="relative overflow-hidden rounded-xl bg-navy-950 p-4" data-theme="dark">
              <div className="nc-gridlines absolute inset-0" aria-hidden="true" />
              <Card variant="glass" className="relative h-full"><CardHeader eyebrow="Glass" title="Business" description="8 vCPU · 16 GB RAM · 320 GB NVMe" />
                <CardBody><p className="font-display text-[32px] font-semibold leading-9 text-ink">৳4,600<span className="type-body-sm text-ink-muted">/month</span></p></CardBody>
                <CardFooter><Button variant="glass" fullWidth>Choose Business</Button></CardFooter></Card>
            </div>
          </div>
          <p className="mt-3 type-body-sm text-ink-subtle">Prices are sample data for layout only.</p>
        </Section>

        <Section id="tables" title="Tables" lead="Sortable headers announce their state, low-priority columns hide on small screens, and the header row stays sticky while scrolling.">
          <DataTable caption="Recent invoices" showCaption columns={invoiceCols} rows={invoices} rowKey={(r) => r.id} />
          <div className="mt-4 grid gap-4 md:grid-cols-2">
            <DataTable caption="Loading state" showCaption columns={invoiceCols.slice(0, 3)} rows={[]} rowKey={(r) => r.id} loading dense />
            <DataTable caption="Empty state" showCaption columns={invoiceCols.slice(0, 3)} rows={[]} rowKey={(r) => r.id} dense empty="No invoices yet. They appear here after your first order." />
          </div>
          <div className="mt-4 flex justify-end"><Pagination page={page} pageCount={12} onPageChange={setPage} /></div>
        </Section>

        <Section id="nav" title="Navigation" lead="TopNav for the public site (floats as glass over heroes), Sidebar for the portal and admin, Tabs for views within a page, Breadcrumbs for depth.">
          <div className="grid gap-6 lg:grid-cols-[256px_1fr]">
            <div className="h-[420px] overflow-hidden rounded-lg border border-line">
              <Sidebar
                activeHref="/services"
                header={<Logo size="sm" />}
                sections={[
                  { items: [
                    { label: "Dashboard", href: "/dashboard", icon: <Icon name="dashboard" /> },
                    { label: "Services", href: "/services", icon: <Icon name="services" />, badge: <Badge>8</Badge> },
                    { label: "Domains", href: "/domains", icon: <Icon name="domain" /> },
                  ] },
                  { title: "Account", items: [
                    { label: "Billing", href: "/billing", icon: <Icon name="billing" />, badge: <Badge tone="danger">1</Badge> },
                    { label: "Support", href: "/support", icon: <Icon name="support" /> },
                    { label: "Settings", href: "/settings", icon: <Icon name="settings" /> },
                  ] },
                ]}
                footer={<div className="flex items-center gap-3 px-2"><Avatar name="Nur Uddin" size="sm" /><span className="type-label truncate text-ink">Nelsis Limited</span></div>}
                className="w-full"
              />
            </div>
            <div className="flex flex-col gap-6">
              <Demo label="Breadcrumbs"><Breadcrumbs items={[{ label: "Services", href: "#" }, { label: "Cloud servers", href: "#" }, { label: "srv-sg-01" }]} /></Demo>
              <Demo label="Tabs · underline"><Tabs label="Server views" items={[
                { id: "overview", label: "Overview", content: <p className="type-body-md text-ink-muted">CPU, memory and network at a glance.</p> },
                { id: "network", label: "Network", content: <p className="type-body-md text-ink-muted">IP addresses, reverse DNS and firewall rules.</p> },
                { id: "backups", label: "Backups", badge: <Badge tone="info">3</Badge>, content: <p className="type-body-md text-ink-muted">Daily snapshots, kept for 7 days.</p> },
                { id: "settings", label: "Settings", content: <p className="type-body-md text-ink-muted">Hostname, OS reinstall and termination.</p> },
              ]} /></Demo>
              <Demo label="Tabs · pill"><Tabs variant="pill" label="Billing cycle" items={[
                { id: "m", label: "Monthly", content: <p className="type-body-sm text-ink-muted">Billed every month.</p> },
                { id: "y", label: "Yearly", content: <p className="type-body-sm text-ink-muted">Two months free.</p> },
              ]} /></Demo>
            </div>
          </div>
        </Section>

        <Section id="overlays" title="Modals & drawers" lead="Built on the native dialog element: focus is trapped, the page behind is inert, Esc closes, and focus returns to the trigger. Destructive confirmations ignore backdrop clicks.">
          <div className="flex flex-wrap gap-3">
            <Button variant="secondary" onClick={() => setModal(true)}>Open modal</Button>
            <Button variant="danger" onClick={() => setConfirm(true)}>Terminate server…</Button>
            <Button variant="secondary" onClick={() => setDrawer(true)}>Open drawer</Button>
          </div>
          <Modal open={modal} onOpenChange={setModal} title="Change billing cycle" description="Your next invoice will reflect the new cycle."
            footer={<><Button variant="ghost" onClick={() => setModal(false)}>Cancel</Button><Button onClick={() => { setModal(false); toast({ tone: "success", title: "Billing cycle updated", description: "Yearly billing starts on your next renewal." }); }}>Save changes</Button></>}>
            <Field label="Cycle"><Select defaultValue="y"><option value="m">Monthly</option><option value="q">Quarterly</option><option value="y">Yearly</option></Select></Field>
          </Modal>
          <Modal open={confirm} onOpenChange={setConfirm} size="sm" dismissible={false} title="Terminate srv-sg-01?" description="All data on this server is deleted permanently. This cannot be undone."
            footer={<><Button variant="ghost" onClick={() => setConfirm(false)}>Keep server</Button><Button variant="danger" onClick={() => { setConfirm(false); toast({ tone: "danger", title: "Demo only", description: "No server was terminated." }); }}>Terminate</Button></>} />
          <Drawer open={drawer} onOpenChange={setDrawer} title="Order summary" description="VPS Pro · Singapore"
            footer={<><Button variant="ghost" onClick={() => setDrawer(false)}>Continue shopping</Button><Button>Checkout</Button></>}>
            <dl className="flex flex-col gap-3 type-body-md">
              {[["VPS Pro (yearly)", "৳28,800"], ["Setup", "৳0"], ["VAT (sample)", "৳4,320"]].map(([k, v]) => (
                <div key={k} className="flex justify-between"><dt className="text-ink-muted">{k}</dt><dd className="tabular-nums text-ink">{v}</dd></div>
              ))}
              <div className="flex justify-between border-t border-line pt-3 type-heading-sm"><dt>Total</dt><dd className="tabular-nums">৳33,120</dd></div>
            </dl>
          </Drawer>
        </Section>

        <Section id="feedback" title="Notifications" lead="Alerts are inline and persistent; toasts confirm actions and disappear after 5s. Errors never auto-dismiss.">
          <div className="grid gap-3 lg:grid-cols-2">
            <Alert tone="info" title="Provisioning in progress">Your VPS will be ready in about a minute. We'll email you when it is.</Alert>
            <Alert tone="success" title="Payment received">Invoice INV-2026-00171 is paid.</Alert>
            <Alert tone="warning" title="Domain expiring in 7 days" action={<Button size="sm" variant="secondary">Renew now</Button>}>example.com expires on 26 Dec 2026.</Alert>
            <Alert tone="danger" title="Service suspended" action={<Button size="sm">Pay invoice</Button>}>srv-sg-02 is suspended for an overdue invoice.</Alert>
          </div>
          <div className="mt-4 flex flex-wrap gap-3">
            <Button variant="secondary" onClick={() => toast({ tone: "success", title: "Server rebooted", description: "srv-sg-01 is back online." })}>Success toast</Button>
            <Button variant="secondary" onClick={() => toast({ tone: "info", title: "Copied to clipboard", action: { label: "Undo", onClick: () => undefined } })}>Info toast</Button>
            <Button variant="secondary" onClick={() => toast({ tone: "danger", title: "Payment failed", description: "Your card was declined. Try another method." })}>Error toast</Button>
          </div>
        </Section>

        <Section id="loading" title="Loading" lead="Skeletons match the shape of the content they replace. Spinners are for actions under 3 seconds; progress bars when duration is known.">
          <div className="grid gap-4 md:grid-cols-3">
            <Demo label="Skeleton card"><div className="flex items-center gap-3"><Skeleton shape="circle" className="size-10" /><div className="flex-1"><SkeletonText lines={2} /></div></div><Skeleton className="mt-4 h-24 w-full" /></Demo>
            <Demo label="Spinners"><div className="flex items-center gap-5 text-primary"><Spinner size="sm" label="Loading" /><Spinner label="Loading" /><Spinner size="lg" label="Loading" /></div></Demo>
            <Demo label="Progress"><div className="flex flex-col gap-4"><Progress label="Provisioning" value={64} showValue /><Progress label="Migrating mailboxes" tone="accent" /></div></Demo>
          </div>
        </Section>

        <Section id="dashboard" title="Dashboard" lead="Components for the customer portal and admin: KPIs, quotas, and one card per service with its live status.">
          <Stagger className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StaggerItem><StatCard label="Active services" value="12" delta="+2" hint="this month" icon={<Icon name="services" />} trend={[6, 7, 7, 8, 9, 10, 10, 12]} /></StaggerItem>
            <StaggerItem><StatCard label="Monthly spend" value="৳18,420" delta="+8.1%" deltaTone="neutral" hint="vs last month" icon={<Icon name="billing" />} trend={[12, 13, 15, 14, 16, 17, 17, 18]} /></StaggerItem>
            <StaggerItem><StatCard label="Wallet balance" value="৳4,200" hint="covers 7 days" icon={<Icon name="wallet" />} /></StaggerItem>
            <StaggerItem><StatCard label="Open tickets" value="1" delta="-3" deltaTone="good" hint="vs last week" icon={<Icon name="support" />} /></StaggerItem>
          </Stagger>
          <div className="mt-4 grid gap-4 lg:grid-cols-3">
            <ResourceCard icon={<Icon name="vps" />} name="srv-sg-01" kind="VPS Pro · Singapore" status="active" href="#"
              meta={[{ label: "IPv4", value: "203.0.113.42", mono: true }, { label: "OS", value: "Ubuntu 24.04" }, { label: "Renews", value: "28 Dec 2026" }, { label: "Plan", value: "4 vCPU · 8 GB" }]}
              actions={<><Button size="sm" variant="secondary" leadingIcon={<Icon name="console" size="sm" />}>Console</Button><Button size="sm" variant="ghost" leadingIcon={<Icon name="reboot" size="sm" />}>Reboot</Button></>} />
            <ResourceCard icon={<Icon name="gpu" />} name="gpu-train-02" kind="GPU server · custom build" status="provisioning"
              meta={[{ label: "IPv4", value: "Assigning…" }, { label: "Order", value: "ORD-2026-0091", mono: true }]}
              footer={<Progress label="Provisioning" value={42} showValue />} />
            <Card>
              <CardHeader title="Hosting usage" description="nelsis.com.bd · Business Hosting" />
              <CardBody>
                <UsageMeter label="Disk" used={41.2} total={50} unit="GB" />
                <UsageMeter label="Bandwidth" used={480} total={1000} unit="GB" />
                <UsageMeter label="Inodes" used={296000} total={300000} unit="files" />
              </CardBody>
            </Card>
          </div>
          <div className="mt-4 grid gap-4 md:grid-cols-2">
            <EmptyState icon={<Icon name="domain" />} title="No domains yet" description="Search for a name and register it in under a minute." action={<Button leadingIcon={<Icon name="search" size="sm" />}>Find a domain</Button>} />
            <Card>
              <CardHeader title="Status pills" description="Every lifecycle state from the Phase 00 architecture." />
              <div className="mt-4 flex flex-wrap gap-2">
                {(["active", "pending", "provisioning", "suspended", "terminated", "failed", "paid", "unpaid", "overdue", "refunded", "expiring", "expired"] as ServiceStatus[]).map((s) => <StatusPill key={s} status={s} />)}
              </div>
            </Card>
          </div>
        </Section>

        <Section id="icons" title="Icons" lead="Lucide on a 24px grid with 1.75 stroke, plus four NELSIS glyphs drawn to the same grid (GPU, VDS, dedicated, cloud node). Use names from the registry, never import icons ad hoc.">
          <div className="grid grid-cols-3 gap-2 sm:grid-cols-5 md:grid-cols-7 lg:grid-cols-9">
            {(Object.keys(icons) as IconName[]).map((n) => (
              <div key={n} className="flex flex-col items-center gap-2 rounded-md border border-line bg-surface px-2 py-4">
                <Icon name={n} size="xl" className="text-ink" />
                <span className="type-mono-sm max-w-full truncate text-ink-subtle">{n}</span>
              </div>
            ))}
          </div>
        </Section>

        <Section id="motion" title="Motion" lead={`UI motion runs ${Math.round(duration.fast * 1000)}–${Math.round(duration.slow * 1000)}ms; cinematic sequences up to ${Math.round(duration.cinematic * 1000)}ms, marketing only. With reduced motion on, movement is removed and content is shown in place.`}>
          <div className="mb-4 flex items-center gap-3"><Button variant="secondary" size="sm" onClick={() => setMotionKey((k) => k + 1)} leadingIcon={<Icon name="reboot" size="sm" />}>Replay</Button><span className="type-body-sm text-ink-muted">Presets: {Object.keys(presets).join(", ")}</span></div>
          <div key={motionKey} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
            {(Object.keys(presets) as (keyof typeof presets)[]).map((p, i) => (
              <Reveal key={p} preset={p} delay={i * 0.08}>
                <Card variant="sunken" padding="sm" className="h-28 justify-between"><span className="type-mono-sm text-ink-subtle">{p}</span><span className="type-heading-sm text-ink">Reveal</span></Card>
              </Reveal>
            ))}
          </div>
          <div className="mt-4 grid gap-4 md:grid-cols-3">
            <Card variant="sunken"><span className="type-overline text-ink-subtle">CountUp</span><span className="mt-2 font-display text-[40px] font-semibold leading-none text-ink tabular-nums"><CountUp key={motionKey} value={99.9} decimals={1} suffix="%" /></span></Card>
            <Card variant="sunken" className="md:col-span-2"><span className="type-overline text-ink-subtle">Libraries</span>
              <ul className="mt-2 grid gap-1 type-body-sm text-ink-muted">
                <li><strong className="text-ink">CSS transitions</strong>: hover, focus, colour and size changes on every component.</li>
                <li><strong className="text-ink">Framer Motion</strong>: entrances, staggered lists, layout changes (Reveal, Stagger, CountUp).</li>
                <li><strong className="text-ink">GSAP</strong>: one-off cinematic and scroll-linked sequences (useGsapTimeline); see the home page hero.</li>
                <li><strong className="text-ink">React Three Fiber</strong>: one 3D scene per page at most, lazy-loaded with a static fallback (CloudSceneLazy).</li>
              </ul>
            </Card>
          </div>
          <div className="mt-4 flex items-center gap-4 rounded-lg border border-line bg-surface p-4"><Sparkline data={[3, 4, 3.5, 5, 4.8, 6, 7.2, 6.8, 8]} label="Traffic trend, rising" /><span className="type-body-sm text-ink-muted">Sparklines are static SVG: no motion needed to read them.</span></div>
        </Section>

        <Section id="responsive" title="Breakpoints" lead="Mobile-first. Design at 375px first, then add columns. Touch targets are at least 40px; primary actions 44px on touch layouts.">
          <DataTable caption="Breakpoints" columns={[
            { key: "n", header: "Name", cell: (r: { n: string; v: number; u: string }) => <span className="type-mono-sm">{r.n}</span> },
            { key: "v", header: "Min width", cell: (r) => `${r.v}px`, align: "right" },
            { key: "u", header: "Layout change", cell: (r) => r.u },
          ]} rows={[
            { n: "base", v: 0, u: "Single column, bottom-sheet drawers, stacked modal actions." },
            { n: "sm", v: breakpoints.sm, u: "Two-column card grids, inline modal actions." },
            { n: "md", v: breakpoints.md, u: "Top nav links appear; tables show secondary columns." },
            { n: "lg", v: breakpoints.lg, u: "Portal sidebar visible; three-column grids." },
            { n: "xl", v: breakpoints.xl, u: "Four-column KPI rows; 1200px content width." },
            { n: "2xl", v: breakpoints["2xl"], u: "Wider marketing grids only." },
          ]} rowKey={(r) => r.n} />
        </Section>

        <Section id="a11y" title="Accessibility" lead="Target: WCAG 2.2 AA across the public site, portal and admin.">
          <ul className="grid gap-3 md:grid-cols-2">
            {[
              ["Contrast", "Text 4.5:1, large text, borders, icons and focus rings 3:1. Checked automatically when tokens build."],
              ["Keyboard", "Everything works with a keyboard. Focus is always visible (2px ring, 2px offset). Tabs use arrow keys; dialogs trap focus and restore it."],
              ["Colour is never alone", "Status pills, alerts and deltas pair colour with text or an icon."],
              ["Motion", "prefers-reduced-motion removes movement, pauses the 3D scene and skips GSAP. Nothing essential depends on animation."],
              ["Transparency", "Glass falls back to solid surfaces under prefers-reduced-transparency or without backdrop-filter."],
              ["Forms", "Visible labels, linked hints and errors, required fields marked in text, errors that say how to fix."],
              ["Semantics", "Landmarks, one h1 per page, table captions, aria-sort on sortable headers, live regions for toasts."],
              ["Language", "lang=\"bn\" on Bangla text so screen readers switch voice; Hind Siliguri in every font stack."],
            ].map(([t, d]) => (
              <li key={t} className="rounded-lg border border-line bg-surface p-4"><p className="type-heading-sm text-ink">{t}</p><p className="mt-1 type-body-sm text-ink-muted">{d}</p></li>
            ))}
          </ul>
        </Section>
      </div>
    </div>
  );
}
