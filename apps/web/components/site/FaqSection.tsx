import type { Faq } from "@/lib/api/types";
import type { ApiResult } from "@/lib/api/client";
import { faqLd } from "@/lib/seo";
import { JsonLd } from "./JsonLd";
import { Markdown } from "./Markdown";
import { Section, SectionHeader } from "./Section";

/** FAQ list from the CMS, with FAQPage structured data. Renders nothing if the CMS has none. */
export function FaqSection({ result, title = "Frequently asked questions", eyebrow = "FAQ", tone = "default", id = "faq" }: { result: ApiResult<Faq[]>; title?: string; eyebrow?: string; tone?: "default" | "subtle"; id?: string }) {
  if (!result.ok || result.data.length === 0) return null;
  return (
    <Section tone={tone} labelledBy={`${id}-title`}>
      <JsonLd data={faqLd(result.data)} />
      <div className="grid gap-10 lg:grid-cols-[1fr_1.6fr]">
        <SectionHeader id={`${id}-title`} eyebrow={eyebrow} title={title} lead={<>Can&apos;t find your answer? <a href="/contact" className="text-primary underline underline-offset-4">Ask our team</a>.</>} />
        <FaqList faqs={result.data} />
      </div>
    </Section>
  );
}

export function FaqList({ faqs }: { faqs: Faq[] }) {
  return (
    <div className="divide-y divide-line rounded-lg border border-line bg-surface">
      {faqs.map((f) => (
        <details key={f.id} className="group px-5 open:pb-4">
          <summary className="flex cursor-pointer list-none items-center justify-between gap-4 py-4 type-heading-sm text-ink [&::-webkit-details-marker]:hidden">
            {f.question}
            <svg viewBox="0 0 20 20" className="size-5 shrink-0 text-ink-muted transition-transform group-open:rotate-45" aria-hidden="true"><path d="M10 4v12M4 10h12" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" /></svg>
          </summary>
          <Markdown className="type-body-md text-ink-muted">{f.answer_md}</Markdown>
        </details>
      ))}
    </div>
  );
}
