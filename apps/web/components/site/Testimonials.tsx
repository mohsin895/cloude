import type { ApiResult } from "@/lib/api/client";
import type { Testimonial } from "@/lib/api/types";
import { Icon } from "@nelsis/ui";
import { Section, SectionHeader } from "./Section";

/** Customer quotes managed in the CMS. Only real, consented quotes are published there;
    when there are none, the section is not rendered at all (no placeholders). */
export function Testimonials({ result }: { result: ApiResult<Testimonial[]> }) {
  if (!result.ok || result.data.length === 0) return null;
  return (
    <Section labelledBy="testimonials-title">
      <SectionHeader id="testimonials-title" eyebrow="Customers" title="What customers say" />
      <ul className="nc-rise grid gap-4 md:grid-cols-2 lg:grid-cols-3">
        {result.data.map((t) => (
          <li key={t.id} className="nc-lift rounded-lg">
            <figure className="flex h-full flex-col gap-4 rounded-lg border border-line bg-surface p-6 elevation-sm">
              <Icon name="quote" size="xl" className="text-primary" />
              <blockquote className="type-body-lg flex-1 text-ink">{t.quote}</blockquote>
              <figcaption className="type-body-sm text-ink-muted">
                <span className="font-semibold text-ink">{t.author_name}</span>
                {t.author_title || t.company ? <>, {[t.author_title, t.company].filter(Boolean).join(", ")}</> : null}
                {t.source_url ? <> · <a href={t.source_url} target="_blank" rel="noopener noreferrer" className="underline underline-offset-4">Source</a></> : null}
              </figcaption>
            </figure>
          </li>
        ))}
      </ul>
    </Section>
  );
}
