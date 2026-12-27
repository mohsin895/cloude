import Link from "next/link";
import { BrandLogo } from "@/components/site/BrandLogo";
import { footerColumns, legalLinks } from "@/lib/content/nav";
import type { SiteConfig } from "@/lib/api/types";
import { TAGLINE } from "@/lib/seo";
import { ConsentPreferencesLink } from "@/components/consent/ConsentManager";

export function SiteFooter({ site, trackingOn = false }: { site: SiteConfig | null; trackingOn?: boolean }) {
  const year = new Date().getFullYear();
  return (
    <footer className="border-t border-line bg-canvas-subtle" aria-labelledby="footer-title">
      <h2 id="footer-title" className="sr-only">Site footer</h2>
      <div className="mx-auto grid max-w-[1200px] gap-10 px-4 py-14 lg:grid-cols-[1.3fr_3fr]">
        <div className="flex flex-col gap-4">
          <BrandLogo size="md" />
          <p className="type-body-sm max-w-[280px] text-ink-muted">{site?.tagline ?? TAGLINE}</p>
          {site ? (
            <ul className="flex flex-col gap-1 type-body-sm text-ink-muted">
              <li>Support: <a href={`mailto:${site.support.email}`} className="text-ink hover:underline underline-offset-4">{site.support.email}</a></li>
              {site.support.phone ? <li>Phone: <a href={`tel:${site.support.phone}`} className="text-ink">{site.support.phone}</a></li> : null}
              {site.address ? <li>{site.address.line1}, {site.address.city}, {site.address.country}</li> : null}
            </ul>
          ) : null}
          {site?.social.length ? (
            <ul className="flex gap-3">{site.social.map((s) => <li key={s.url}><a href={s.url} rel="noopener noreferrer" target="_blank" className="type-label text-ink-muted hover:text-ink">{s.label}</a></li>)}</ul>
          ) : null}
        </div>
        <div className="grid grid-cols-2 gap-8 sm:grid-cols-3 lg:grid-cols-5">
          {footerColumns.map((c) => (
            <nav key={c.title} aria-label={c.title}>
              <p className="type-overline mb-3 text-ink-subtle">{c.title}</p>
              <ul className="flex flex-col gap-2">
                {c.links.map((l) => <li key={l.href}><Link href={l.href} className="type-body-sm text-ink-muted hover:text-ink">{l.label}</Link></li>)}
              </ul>
            </nav>
          ))}
        </div>
      </div>
      <div className="border-t border-line">
        <div className="mx-auto flex max-w-[1200px] flex-col gap-3 px-4 py-6 md:flex-row md:items-center md:justify-between">
          <p className="type-body-sm text-ink-subtle">© {year} {site?.legal_name ?? "Nelsis Limited"}. All rights reserved.</p>
          <nav aria-label="Legal"><ul className="flex flex-wrap gap-x-5 gap-y-2">{legalLinks.map((l) => <li key={l.href}><Link href={l.href} className="type-body-sm text-ink-muted hover:text-ink">{l.label}</Link></li>)}{trackingOn ? <li><ConsentPreferencesLink enabled /></li> : null}</ul></nav>
        </div>
      </div>
    </footer>
  );
}
