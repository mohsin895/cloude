import type { Metadata } from "next";
import { Icon } from "@nelsis/ui";
import { getFaqs, getSiteConfig } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section, SectionHeader } from "@/components/site/Section";
import { FeatureGrid } from "@/components/site/FeatureGrid";
import { FaqSection } from "@/components/site/FaqSection";
import { ContactForm } from "@/components/site/ContactForm";

export const revalidate = 3600;
export const metadata: Metadata = pageMetadata({
  title: "Enterprise Solutions: Infrastructure Under Contract",
  description: "Enterprise cloud infrastructure from NELSIS CLOUD: master services agreements, written SLAs, dedicated engineers, custom architecture, and invoicing in BDT or USD.",
  path: "/enterprise",
});

export default async function EnterprisePage() {
  const [faqs, site] = await Promise.all([getFaqs("enterprise"), getSiteConfig()]);
  const sla = site.ok ? site.data.sla.uptime_target_percent : null;
  return (
    <>
      <PageHero
        crumbs={[{ name: "Enterprise Solutions", path: "/enterprise" }]}
        eyebrow="Enterprise"
        title="Infrastructure for organisations that need commitments in writing"
        lead="Dedicated engineers, custom architecture, contractual service levels and procurement-friendly billing for banks, manufacturers, universities, government suppliers and growing technology companies."
        illustration="enterprise"
        highlights={["Master services agreement and written SLA", "Named technical account manager", "Invoicing and documentation for procurement"]}
        actions={<a href="#talk" className="type-label inline-flex h-12 items-center rounded-md bg-primary px-6 text-primary-ink hover:bg-primary-hover">Talk to the enterprise team</a>}
      />
      <Section labelledBy="ent-what">
        <SectionHeader id="ent-what" eyebrow="What we deliver" title="One partner from design to day-two operations" />
        <FeatureGrid items={[
          { icon: "layers", title: "Solution architecture", body: "We design compute, storage, network and recovery around your workloads and constraints." },
          { icon: "dedicated", title: "Dedicated and private infrastructure", body: "Single-tenant servers, private networking and isolated environments." },
          { icon: "settings", title: "Managed operations", body: "Monitoring, patching, backups and incident response handled by our engineers." },
          { icon: "security", title: "Security reviews", body: "Hardening, access reviews and support for your audit and compliance processes." },
          { icon: "transfer", title: "Migrations", body: "Planned moves from on-premises or other providers, with rollback plans." },
          { icon: "receipt", title: "Procurement-friendly billing", body: "Quotes, purchase orders, consolidated invoices and contract terms in BDT or USD." },
        ]} />
      </Section>
      <Section tone="subtle" labelledBy="ent-how">
        <SectionHeader id="ent-how" eyebrow="How engagements work" title="A clear path from first call to production" />
        <ol className="grid gap-4 md:grid-cols-4">
          {[["Discovery", "We learn your workloads, users, constraints and timelines."], ["Proposal", "Architecture, scope of management, SLA terms and pricing in writing."], ["Onboarding", "Provisioning, migration and acceptance testing against agreed criteria."], ["Operate and review", "Monthly reports, review meetings and continuous improvement."]].map(([t, b], i) => (
            <li key={t} className="flex flex-col gap-2 rounded-lg border border-line bg-surface p-5">
              <span className="type-overline text-primary">Step {i + 1}</span>
              <h3 className="type-heading-sm text-ink">{t}</h3>
              <p className="type-body-sm text-ink-muted">{b}</p>
            </li>
          ))}
        </ol>
        <p className="type-body-sm mt-6 text-ink-muted">
          <Icon name="document" size="sm" className="mr-1 inline align-[-2px]" />
          {sla != null ? `Standard SLA target: ${sla}% availability; enterprise agreements can set higher commitments and response times.` : "Availability commitments, response times and service credits are agreed in each contract's SLA."}
        </p>
      </Section>
      <Section id="talk" labelledBy="talk-t" className="scroll-mt-20">
        <div className="grid gap-10 lg:grid-cols-[1fr_1.4fr]">
          <SectionHeader id="talk-t" eyebrow="Contact" title="Talk to the enterprise team" lead="Tell us about your organisation and what you need. An engineer and an account manager will reply." />
          <div className="rounded-2xl border border-line bg-surface p-6 elevation-sm md:p-8"><ContactForm defaultTopic="enterprise" submitLabel="Contact enterprise sales" messageLabel="Your requirements" /></div>
        </div>
      </Section>
      <FaqSection result={faqs} tone="subtle" title="Enterprise questions" />
    </>
  );
}
