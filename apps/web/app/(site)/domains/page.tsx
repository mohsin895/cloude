import type { Metadata } from "next";
import Link from "next/link";
import { getFaqs, getTlds } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section, SectionHeader } from "@/components/site/Section";
import { DomainSearch } from "@/components/site/DomainSearch";
import { TldTable } from "@/components/site/TldTable";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { FeatureGrid } from "@/components/site/FeatureGrid";
import { FaqSection } from "@/components/site/FaqSection";
import { CtaBand } from "@/components/site/CtaBand";
import { Illustration } from "@/components/site/Illustration";

export const revalidate = 300;
export const metadata: Metadata = pageMetadata({
  title: "Domain Registration: Search and Register Domains",
  description: "Search domain availability and register .com, .net, .org and more, plus .com.bd through the national registry. Free DNS management and transparent renewal prices.",
  path: "/domains",
});

export default async function DomainsPage() {
  const [tlds, faqs] = await Promise.all([getTlds(), getFaqs("domains")]);
  return (
    <>
      <PageHero
        crumbs={[{ name: "Domain Registration", path: "/domains" }]}
        eyebrow="Domains"
        title="Find the domain your business will be known by"
        lead="Search across popular extensions, see the first-year and renewal price side by side, and manage DNS in the same account as your hosting and email."
        aside={<div className="flex flex-col gap-4"><Illustration kind="domain" className="mx-auto hidden w-full max-w-[420px] lg:block" /><DomainSearch readQueryParam /></div>}
      />
      <Section labelledBy="tld-title">
        <SectionHeader id="tld-title" eyebrow="Pricing" title="Domain extension prices" lead="Renewal prices are always shown, so there are no surprises in year two." />
        {tlds.ok ? <TldTable tlds={tlds.data} /> : <ApiUnavailable what="Domain pricing" />}
      </Section>
      <Section tone="subtle" labelledBy="dom-feat">
        <SectionHeader id="dom-feat" eyebrow="Included" title="Every domain comes with" />
        <FeatureGrid items={[
          { icon: "network", title: "DNS management", body: "Edit A, AAAA, CNAME, MX, TXT and other records from the portal." },
          { icon: "security", title: "Registrar lock", body: "Transfer lock is on by default to prevent unauthorised transfers." },
          { icon: "fingerprint", title: "WHOIS privacy where supported", body: "Hide your personal contact details on extensions whose registry allows it." },
          { icon: "reboot", title: "Auto-renew", body: "Renew from your wallet or saved payment method before expiry, with reminders." },
          { icon: "email", title: "Email forwarding", body: "Forward addresses on your domain to an existing inbox, or add full business email." },
          { icon: "domain", title: ".bd domains", body: "We handle .com.bd and other .bd registrations with the national registry and guide you through the documents." },
        ]} />
      </Section>
      <FaqSection result={faqs} title="Domain questions" />
      <CtaBand title="Already have a domain elsewhere?" lead="Transfer it to NELSIS CLOUD and manage it beside your hosting and email." primary={{ label: "Transfer a domain", href: "/domains/transfer" }} secondary={{ label: "Business email", href: "/business-email" }} />
      <p className="sr-only"><Link href="/domains/transfer">Domain transfer</Link></p>
    </>
  );
}
