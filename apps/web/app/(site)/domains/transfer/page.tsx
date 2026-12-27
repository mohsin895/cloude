import type { Metadata } from "next";
import { getFaqs, getTlds } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section, SectionHeader } from "@/components/site/Section";
import { TransferChecker } from "@/components/site/TransferChecker";
import { TldTable } from "@/components/site/TldTable";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { FaqSection } from "@/components/site/FaqSection";
import { CtaBand } from "@/components/site/CtaBand";

export const revalidate = 300;
export const metadata: Metadata = pageMetadata({
  title: "Domain Transfer: Move Your Domains to NELSIS CLOUD",
  description: "Check transfer eligibility, then move your domain with its authorization code. Transfers add a year to the expiry date and keep your website online.",
  path: "/domains/transfer",
});

const steps = [
  ["Unlock at your current registrar", "Turn off the transfer lock in your current registrar's dashboard."],
  ["Get the authorization code", "Also called the EPP or auth code. Your registrar emails it or shows it in the dashboard."],
  ["Check eligibility and pay", "Use the checker on this page, then enter the code at checkout. The transfer fee includes one year of renewal for most extensions."],
  ["Approve and wait", "Some registries send an approval email. Most transfers complete within 5 to 7 days; your site and email keep working."],
];

export default async function TransferPage() {
  const [faqs, tlds] = await Promise.all([getFaqs("domain-transfer"), getTlds()]);
  return (
    <>
      <PageHero
        crumbs={[{ name: "Domain Registration", path: "/domains" }, { name: "Domain Transfer", path: "/domains/transfer" }]}
        eyebrow="Domain Transfer"
        title="Bring your domains home, without downtime"
        lead="Move domains from another registrar in four steps. Your nameservers stay the same during the transfer, so your website and email keep working."
        aside={<div className="rounded-2xl border border-line bg-surface p-6 elevation-md"><TransferChecker /></div>}
      />
      <Section labelledBy="steps-title">
        <SectionHeader id="steps-title" eyebrow="How it works" title="Four steps to transfer a domain" />
        <ol className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
          {steps.map(([t, b], i) => (
            <li key={t} className="relative flex flex-col gap-3 rounded-lg border border-line bg-surface p-5">
              <span className="type-mono-md inline-flex size-9 items-center justify-center rounded-full bg-primary text-primary-ink">{i + 1}</span>
              <h3 className="type-heading-sm text-ink">{t}</h3>
              <p className="type-body-sm text-ink-muted">{b}</p>
            </li>
          ))}
        </ol>
      </Section>
      <Section tone="subtle" labelledBy="tr-price">
        <SectionHeader id="tr-price" eyebrow="Pricing" title="Transfer prices by extension" />
        {tlds.ok ? <TldTable tlds={tlds.data} /> : <ApiUnavailable what="Transfer pricing" />}
      </Section>
      <FaqSection result={faqs} title="Transfer questions" />
      <CtaBand title="Moving more than a few domains?" lead="Our team can handle bulk transfers and portfolio consolidation." primary={{ label: "Contact sales", href: "/contact?topic=sales" }} />
    </>
  );
}
