import type { Metadata } from "next";
import Link from "next/link";
import { buttonVariants } from "@nelsis/ui";
import { getSiteConfig } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section, SectionHeader } from "@/components/site/Section";
import { FeatureGrid } from "@/components/site/FeatureGrid";
import { CtaBand } from "@/components/site/CtaBand";

export const revalidate = 3600;
export const metadata: Metadata = pageMetadata({
  title: "About Nelsis Cloud",
  description: "NELSIS CLOUD is the cloud infrastructure platform of Nelsis Limited: hosting, servers, domains and email with local billing, honest pricing and engineers who answer.",
  path: "/about",
});

export default async function AboutPage() {
  const site = await getSiteConfig();
  const s = site.ok ? site.data : null;
  return (
    <>
      <PageHero crumbs={[{ name: "About", path: "/about" }]} eyebrow="About us" title="World-class infrastructure, billed and supported like a local company" lead={`NELSIS CLOUD is the cloud infrastructure platform of ${s?.legal_name ?? "Nelsis Limited"}. We bring hosting, servers, domains and business email together in one account, priced in taka or dollars and supported by people who understand your business.`} illustration="cloud" />
      <Section labelledBy="why">
        <div className="grid gap-10 lg:grid-cols-2">
          <SectionHeader id="why" eyebrow="Why we built it" title="Getting online shouldn't mean juggling five providers" />
          <div className="flex flex-col gap-4 type-body-lg text-ink-muted">
            <p>Businesses in Bangladesh and across the region often buy a domain in one place, hosting in another, email from a third and servers from an overseas provider that only accepts foreign cards.</p>
            <p>We built NELSIS CLOUD so that one account covers all of it: local payment methods, BDT invoices, clear renewal prices, and support from engineers in English and Bangla, on infrastructure that can reach customers worldwide.</p>
          </div>
        </div>
      </Section>
      <Section tone="subtle" labelledBy="principles">
        <SectionHeader id="principles" eyebrow="How we work" title="Principles we hold ourselves to" />
        <FeatureGrid items={[
          { icon: "receipt", title: "Prices you can plan around", body: "Renewal prices are shown next to every offer. No hidden fees at checkout." },
          { icon: "payment", title: "Pay the way you already pay", body: "Local gateways, mobile financial services and bank transfer, with USD for international customers." },
          { icon: "check", title: "Only claims we can back", body: "We publish what is true today and label what is still in development." },
          { icon: "security", title: "Security as a process", body: "Layered protection and honest communication when something goes wrong." },
          { icon: "support", title: "Engineers, not scripts", body: "Support from people who can see your service and fix it." },
          { icon: "layers", title: "Room to grow", body: "Start with hosting, add servers, GPUs and managed services on the same account." },
        ]} />
      </Section>
      <Section labelledBy="company">
        <SectionHeader id="company" eyebrow="Company" title="The company behind the platform" />
        <dl className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {[["Legal name", s?.legal_name ?? "Nelsis Limited"], ["Product", s?.name ?? "NELSIS CLOUD"], ["Support", s?.support.email ?? "Via the contact page"], ...(s?.address ? [["Registered address", `${s.address.line1}, ${s.address.city}, ${s.address.country}`]] : [])].map(([k, v]) => (
            <div key={k} className="rounded-lg border border-line bg-surface p-5"><dt className="type-overline text-ink-subtle">{k}</dt><dd className="type-body-md mt-1 text-ink">{v}</dd></div>
          ))}
        </dl>
        <div className="mt-8 flex flex-wrap gap-3"><Link href="/contact" className={buttonVariants({})}>Contact us</Link><Link href="/data-centers" className={buttonVariants({ variant: "secondary" })}>Our locations</Link></div>
      </Section>
      <CtaBand title="Build on NELSIS CLOUD" lead="Start with a domain or a single website, and grow from there." primary={{ label: "Get started", href: "/domains" }} secondary={{ label: "See pricing", href: "/pricing" }} />
    </>
  );
}
