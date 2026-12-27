import type { Metadata } from "next";
import Link from "next/link";
import { Badge, Icon, buttonVariants, cn, type IconName } from "@nelsis/ui";
import { getCategories, getCategoryPlans, getFaqs, getLocations, getSiteConfig, getTestimonials } from "@/lib/api/endpoints";
import { pageMetadata, TAGLINE } from "@/lib/seo";
import { products, pathForCategory, productBySlug } from "@/lib/content/products";
import { ScrollProgress } from "@nelsis/ui/motion";
import { HomeHero } from "@/components/home/HomeHero";
import { CategoryGrid } from "@/components/home/CategoryGrid";
import { InfraStack } from "@/components/home/InfraStack";
import { FeaturedPlans } from "@/components/home/FeaturedPlans";
import { PlanTabs } from "@/components/site/PlanGrid";
import { Section, SectionHeader } from "@/components/site/Section";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { WorldMap } from "@/components/site/WorldMap";
import { FeatureGrid } from "@/components/site/FeatureGrid";
import { Testimonials } from "@/components/site/Testimonials";
import { FaqSection } from "@/components/site/FaqSection";
import { CtaBand } from "@/components/site/CtaBand";
import { JsonLd } from "@/components/site/JsonLd";
import { plansLd } from "@/lib/seo";
import type { FeatureStatus } from "@/lib/api/types";

export const revalidate = 300;

export const metadata: Metadata = {
  ...pageMetadata({
    title: "Hosting, Cloud Servers, Domains and Business Email",
    description: "NELSIS CLOUD: web hosting, VPS, VDS, dedicated and GPU servers, domains and business email under one account. Pay in BDT or USD. " + TAGLINE,
    path: "/",
  }),
  title: { absolute: "NELSIS CLOUD: Hosting, Cloud Servers, Domains and Business Email" },
};

const SERVER_TABS = [
  { id: "vps", label: "VPS", page: "vps-hosting" },
  { id: "vds", label: "VDS", page: "vds-hosting" },
  { id: "dedicated", label: "Dedicated", page: "dedicated-servers" },
  { id: "gpu", label: "GPU", page: "gpu-servers" },
];

const statusBadge: Record<FeatureStatus, { tone: "success" | "info" | "neutral"; label: string }> = {
  live: { tone: "success", label: "Available" },
  beta: { tone: "info", label: "Beta" },
  planned: { tone: "neutral", label: "In development" },
};

export default async function HomePage() {
  const [site, categories, locations, testimonials, faqs, ...serverPlans] = await Promise.all([
    getSiteConfig(), getCategories(), getLocations(), getTestimonials(), getFaqs("home"),
    ...SERVER_TABS.map((t) => getCategoryPlans(t.id)),
  ]);
  const [shared, email, cloud] = await Promise.all([getCategoryPlans("shared-hosting"), getCategoryPlans("business-email"), getCategoryPlans("cloud-hosting")]);

  const links = Object.fromEntries(products.map((p) => [p.apiCategory, { href: `/${p.slug}`, icon: p.icon as IconName }]));
  const serverGroups = SERVER_TABS.flatMap((t, i) => {
    const r = serverPlans[i];
    return r && r.ok && r.data.plans.length ? [{ id: t.id, label: t.label, categoryName: r.data.category.name, plans: r.data.plans }] : [];
  });
  const featured = [shared, cloud, email].flatMap((r) => {
    if (!r.ok) return [];
    const plan = r.data.plans.find((p) => p.featured) ?? r.data.plans[0];
    const href = pathForCategory(r.data.category.slug);
    return plan && href ? [{ categoryName: r.data.category.name, href, icon: productBySlug[href.slice(1)]?.icon ?? ("services" as IconName), plan }] : [];
  });
  const locs = locations.ok ? locations.data : [];
  const live = locs.filter((l) => l.status === "live");
  const regions = new Set(live.map((l) => l.region)).size;
  const features = site.ok ? site.data.features : null;
  const sla = site.ok ? site.data.sla.uptime_target_percent : null;
  const vps = serverPlans[0];

  return (
    <>
      {vps && vps.ok ? <JsonLd data={plansLd(vps.data.category.name, vps.data.plans, "/vps-hosting")} /> : null}
      <ScrollProgress />
      <HomeHero locations={locs} />

      <div className="relative border-y border-line bg-canvas-subtle py-4" aria-label="Services">
        <div className="nc-marquee">
          {[0, 1].map((n) => (
            <ul key={n} aria-hidden={n === 1 ? "true" : undefined}>
              {products.map((p) => (
                <li key={p.slug}>
                  <Link href={`/${p.slug}`} tabIndex={n === 1 ? -1 : undefined} className="type-label inline-flex items-center gap-2 whitespace-nowrap rounded-full border border-line bg-surface px-4 py-2 text-ink-muted transition-colors hover:border-primary hover:text-ink">
                    <Icon name={p.icon as IconName} size="sm" className="text-primary" />{p.navLabel}
                  </Link>
                </li>
              ))}
            </ul>
          ))}
        </div>
      </div>

      <Section tone="subtle" labelledBy="cat-title">
        <SectionHeader id="cat-title" eyebrow="Everything in one account" title="Choose what you need to build" lead="Every service shares one login, one wallet and one support team." />
        {categories.ok ? <CategoryGrid categories={categories.data} links={links} /> : <ApiUnavailable what="The product catalog" />}
      </Section>

      <Section labelledBy="stack-title">
        <SectionHeader id="stack-title" eyebrow="How it fits together" title="From a visitor's click to your server and back" lead="Choose a layer to see what happens there and which services cover it." />
        <InfraStack />
      </Section>

      <Section tone="subtle" labelledBy="servers-title">
        <SectionHeader id="servers-title" eyebrow="Cloud servers" title="Compare server packages" lead="From a first VPS to single-tenant hardware and GPUs. Pick a billing cycle to see the effective monthly price." action={<Link href="/compare" className={buttonVariants({ variant: "secondary" })}>Full comparison</Link>} />
        {serverGroups.length ? <PlanTabs groups={serverGroups} /> : <ApiUnavailable what="Server pricing" />}
      </Section>

      <Section labelledBy="perf-title">
        <div className="grid gap-10 lg:grid-cols-[1fr_1.3fr] lg:items-center">
          <SectionHeader id="perf-title" eyebrow="Performance and reliability" title="Built so your services stay fast and recoverable" lead={sla != null ? <>Our published SLA targets {sla}% availability. <Link className="text-primary underline underline-offset-4" href="/legal/sla">Read the SLA</Link>.</> : <>Service levels, maintenance windows and credits are defined in our <Link className="text-primary underline underline-offset-4" href="/legal/sla">Service Level Agreement</Link>.</>} />
          <FeatureGrid columns={2} items={[
            { icon: "storage", title: "NVMe storage", body: "Hosting and servers run on NVMe drives for fast databases and page builds." },
            { icon: "cpu", title: "Resources you can see", body: "CPU, memory and I/O limits are listed on every plan and visible in the dashboard." },
            { icon: "backup", title: "Backups away from the server", body: "Off-site, encrypted copies with self-service restore." },
            { icon: "activity", title: "Monitored around the clock", body: "Automated monitoring and alerting across our infrastructure." },
          ]} />
        </div>
      </Section>

      <Section tone="deep" labelledBy="map-title">
        <SectionHeader id="map-title" eyebrow="Global infrastructure" title="Deploy close to your customers" lead={locations.ok ? `${live.length} live location${live.length === 1 ? "" : "s"} across ${regions} region${regions === 1 ? "" : "s"}${locs.length > live.length ? `, with ${locs.length - live.length} more coming` : ""}.` : undefined} action={<Link href="/data-centers" className={buttonVariants({ variant: "glass" })}>All locations</Link>} />
        {locations.ok ? (
          <div className="relative rounded-2xl border border-line-glass p-2 md:p-6">
            <WorldMap locations={locs} className="h-auto w-full" />
            <ul className="sr-only">{locs.map((l) => <li key={l.code}>{l.city}, {l.country}: {l.status === "live" ? "live" : "coming soon"}</li>)}</ul>
          </div>
        ) : <ApiUnavailable what="Location data" />}
      </Section>

      <Section labelledBy="sec-title">
        <SectionHeader id="sec-title" eyebrow="Security" title="Security is a layered process, and we take every layer seriously" lead="No provider can promise to be immune to attacks. Here is what we do to reduce the risk." />
        <FeatureGrid items={[
          { icon: "ssl", title: "HTTPS everywhere", body: "Free, automatically renewed certificates for every hosted domain." },
          { icon: "fingerprint", title: "Two-factor sign-in", body: "Protect your account with an authenticator app and recovery codes." },
          { icon: "payment", title: "Verified payments", body: "Services activate only after the payment provider confirms payment to our servers. We never store card numbers." },
          { icon: "document", title: "Audit trail", body: "Logins, service actions and billing changes are logged and visible to account owners." },
          { icon: "apiKey", title: "Least-privilege access", body: "Provider credentials are encrypted and never exposed to the browser; team roles limit who can do what." },
          { icon: "alert", title: "Abuse handling", body: "A dedicated process for spam, phishing and malware reports keeps the network clean for everyone." },
        ]} />
      </Section>

      <Section tone="subtle" labelledBy="ai-title">
        <SectionHeader id="ai-title" eyebrow="AI capabilities" title="AI that helps, with humans in control" lead="We are building AI features into the portal. Each one works within your permissions and never takes destructive actions without your confirmation." />
        <ul className="nc-rise grid gap-4 md:grid-cols-3">
          {([
            ["bot", "Support assistant", "Answers questions from our knowledge base and your service details, and hands over to an engineer when needed.", features?.ai_assistant],
            ["ai", "Plan recommendations", "Describe your project and get a suggested plan and server size, with the reasoning shown.", features?.ai_assistant],
            ["scan", "Usage insight", "Explanations of invoices and alerts when usage changes unexpectedly.", features?.ai_assistant],
          ] as const).map(([icon, title, body, st]) => (
            <li key={title} className="nc-lift flex flex-col gap-3 rounded-xl border border-line bg-surface p-6">
              <div className="flex items-center justify-between">
                <span className="inline-flex size-10 items-center justify-center rounded-md bg-primary-soft text-primary-soft-ink"><Icon name={icon} size="lg" /></span>
                {st ? <Badge tone={statusBadge[st].tone}>{statusBadge[st].label}</Badge> : null}
              </div>
              <h3 className="type-heading-sm text-ink">{title}</h3>
              <p className="type-body-sm text-ink-muted">{body}</p>
            </li>
          ))}
        </ul>
      </Section>

      <Testimonials result={testimonials} />

      <Section labelledBy="price-title">
        <SectionHeader id="price-title" eyebrow="Pricing" title="Clear prices, in taka or dollars" lead="What you see is what renews: regular prices are always shown next to any offer." action={<Link href="/pricing" className={buttonVariants({ variant: "secondary" })}>All pricing</Link>} />
        {featured.length ? <FeaturedPlans items={featured} /> : <ApiUnavailable />}
      </Section>

      <FaqSection result={faqs} tone="subtle" />

      <CtaBand title="Start with a domain, grow to a fleet of servers" lead="Create one account for everything you host. Upgrade or add services whenever you need them." primary={{ label: "Find your domain", href: "/domains" }} secondary={{ label: "Talk to sales", href: "/contact?topic=sales" }} />
    </>
  );
}
