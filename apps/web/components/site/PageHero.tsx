import * as React from "react";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { Reveal, SplitText } from "@nelsis/ui/motion";
import { Illustration } from "./Illustration";
import { JsonLd } from "./JsonLd";
import { breadcrumbLd } from "@/lib/seo";
import type { IllustrationKind } from "@/lib/content/products";

export interface Crumb { name: string; path: string }

/** Inner-page hero: breadcrumbs (+ BreadcrumbList JSON-LD), eyebrow, H1, lead, actions and an illustration. */
export function PageHero({ crumbs, eyebrow, title, lead, actions, illustration, aside, highlights }: {
  crumbs: Crumb[];
  eyebrow?: string;
  title: React.ReactNode;
  lead?: React.ReactNode;
  actions?: React.ReactNode;
  illustration?: IllustrationKind;
  aside?: React.ReactNode;
  highlights?: string[];
}) {
  const all = [{ name: "Home", path: "/" }, ...crumbs];
  return (
    <section className="relative overflow-hidden border-b border-line bg-canvas-subtle">
      <JsonLd data={breadcrumbLd(all)} />
      <div className="nc-aurora" aria-hidden="true"><i /></div>
      <div className="nc-gridlines pointer-events-none absolute inset-0" aria-hidden="true" />
      <div className="relative mx-auto grid max-w-[1200px] items-center gap-10 px-4 pb-14 pt-10 md:pb-20 md:pt-14 lg:grid-cols-[1.15fr_1fr]">
        <Reveal preset="fadeUp" amount={0.01} className="flex flex-col gap-5">
          <nav aria-label="Breadcrumb">
            <ol className="flex flex-wrap items-center gap-1.5 type-body-sm text-ink-muted">
              {all.map((c, i) => (
                <li key={c.path} className="flex items-center gap-1.5">
                  {i < all.length - 1 ? <Link href={c.path} className="hover:text-ink hover:underline underline-offset-4">{c.name}</Link> : <span aria-current="page" className="text-ink">{c.name}</span>}
                  {i < all.length - 1 ? <span aria-hidden="true" className="text-ink-subtle">/</span> : null}
                </li>
              ))}
            </ol>
          </nav>
          {eyebrow ? <Badge tone="primary" className="nc-badge-glow self-start">{eyebrow}</Badge> : null}
          <h1 className="type-heading-xl sm:type-display-lg text-ink text-balance">{typeof title === "string" ? <SplitText text={title} /> : title}</h1>
          {lead ? <p className="type-body-lg max-w-[600px] text-ink-muted">{lead}</p> : null}
          {highlights?.length ? (
            <ul className="flex flex-col gap-2">
              {highlights.map((h) => (
                <li key={h} className="flex items-start gap-2.5 type-body-md text-ink">
                  <svg viewBox="0 0 20 20" className="mt-0.5 size-5 shrink-0 text-success" aria-hidden="true"><path fill="currentColor" d="M10 2a8 8 0 1 0 0 16 8 8 0 0 0 0-16Zm-1.2 11.2L5.6 10l1.3-1.3 1.9 1.9 4.3-4.3 1.3 1.3-5.6 5.6Z" /></svg>
                  {h}
                </li>
              ))}
            </ul>
          ) : null}
          {actions ? <div className="mt-1 flex flex-wrap gap-3">{actions}</div> : null}
        </Reveal>
        {aside ?? (illustration ? <Reveal preset="scaleIn" amount={0.01} delay={0.15}><Illustration kind={illustration} className="nc-float mx-auto w-full max-w-[480px]" /></Reveal> : null)}
      </div>
    </section>
  );
}
