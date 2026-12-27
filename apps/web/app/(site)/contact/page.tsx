import type { Metadata } from "next";
import Link from "next/link";
import { Icon } from "@nelsis/ui";
import { getSiteConfig } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section } from "@/components/site/Section";
import { ContactForm } from "@/components/site/ContactForm";

export const metadata: Metadata = pageMetadata({
  title: "Contact NELSIS CLOUD",
  description: "Contact NELSIS CLOUD sales, support, billing or the enterprise team. Report abuse or ask about partnerships.",
  path: "/contact",
});

const TOPICS = ["sales", "enterprise", "support", "billing", "partnership", "abuse"];

export default async function ContactPage({ searchParams }: { searchParams: Promise<{ topic?: string }> }) {
  const [{ topic }, site] = await Promise.all([searchParams, getSiteConfig()]);
  const s = site.ok ? site.data : null;
  return (
    <>
      <PageHero crumbs={[{ name: "Contact", path: "/contact" }]} eyebrow="Contact" title="Talk to a person who can help" lead="Sales questions, technical problems, billing, partnerships or abuse reports: choose a topic and your message goes to the right team." illustration="email" />
      <Section>
        <div className="grid gap-10 lg:grid-cols-[1.5fr_1fr]">
          <div className="rounded-2xl border border-line bg-surface p-6 elevation-sm md:p-8">
            <h2 className="type-heading-lg mb-6 text-ink">Send us a message</h2>
            <ContactForm defaultTopic={topic && TOPICS.includes(topic) ? topic : "sales"} />
          </div>
          <aside className="flex flex-col gap-4" aria-label="Other ways to reach us">
            {[
              { icon: "support" as const, title: "Existing customers", body: <>Open a ticket from your customer portal so we can see your services.</> },
              { icon: "email" as const, title: "Email", body: s ? <a href={`mailto:${s.support.email}`} className="text-primary underline underline-offset-4">{s.support.email}</a> : "Shown here once configured." },
              ...(s?.support.phone ? [{ icon: "phone" as const, title: "Phone", body: <a href={`tel:${s.support.phone}`} className="text-primary">{s.support.phone}</a> }] : []),
              { icon: "clock" as const, title: "Hours", body: s?.support.hours ?? "Published once support hours are confirmed." },
              { icon: "book" as const, title: "Self-service", body: <>Most questions are answered in the <Link href="/knowledge-base" className="text-primary underline underline-offset-4">knowledge base</Link>.</> },
            ].map((c) => (
              <div key={c.title} className="flex gap-4 rounded-lg border border-line bg-surface p-5">
                <span className="inline-flex size-10 shrink-0 items-center justify-center rounded-md bg-primary-soft text-primary-soft-ink"><Icon name={c.icon} size="lg" /></span>
                <div><h3 className="type-heading-sm text-ink">{c.title}</h3><p className="type-body-sm text-ink-muted">{c.body}</p></div>
              </div>
            ))}
          </aside>
        </div>
      </Section>
    </>
  );
}
