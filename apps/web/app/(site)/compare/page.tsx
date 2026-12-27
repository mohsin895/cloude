import type { Metadata } from "next";
import { getCategoryPlans, getLocations } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { pathForCategory } from "@/lib/content/products";
import { PageHero } from "@/components/site/PageHero";
import { Section } from "@/components/site/Section";
import { PlanCompare, type CompareGroup } from "@/components/site/PlanCompare";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { CtaBand } from "@/components/site/CtaBand";

export const revalidate = 300;
export const metadata: Metadata = pageMetadata({
  title: "Compare Plans: Hosting and Server Specifications Side by Side",
  description: "Compare NELSIS CLOUD hosting, VPS, VDS, dedicated and GPU plans side by side: CPU, memory, storage, features, locations and monthly price.",
  path: "/compare",
});

const GROUPS = [
  ["vps", "VPS"], ["vds", "VDS"], ["dedicated", "Dedicated"], ["gpu", "GPU"],
  ["shared-hosting", "Shared"], ["wordpress-hosting", "WordPress"], ["cloud-hosting", "Cloud hosting"], ["business-hosting", "Business"],
] as const;

export default async function ComparePage() {
  const [locations, ...results] = await Promise.all([getLocations(), ...GROUPS.map(([s]) => getCategoryPlans(s))]);
  const groups: CompareGroup[] = GROUPS.flatMap(([slug, label], i) => {
    const r = results[i];
    return r && r.ok && r.data.plans.length ? [{ id: slug, label, plans: r.data.plans, href: pathForCategory(slug) ?? "/pricing" }] : [];
  });
  const names = Object.fromEntries((locations.ok ? locations.data : []).map((l) => [l.code, l.city]));
  return (
    <>
      <PageHero crumbs={[{ name: "Compare Plans", path: "/compare" }]} eyebrow="Compare" title="Compare plans side by side" lead="Every specification the plans list, in one table. Rows update automatically as plans change in our catalog." illustration="vds" actions={<div className="flex flex-wrap gap-3"><a href="/search" className="type-label inline-flex h-10 items-center rounded-md bg-primary px-4 text-primary-ink">Pick plans to compare in detail</a><a href="/recommend" className="type-label inline-flex h-10 items-center rounded-md border border-line px-4 text-ink">Help me choose</a></div>} />
      <Section labelledBy="cmp">
        <h2 id="cmp" className="sr-only">Plan comparison</h2>
        {groups.length ? <PlanCompare groups={groups} locationNames={names} /> : <ApiUnavailable what="Plan data" />}
      </Section>
      <Section tone="subtle">
        <div className="grid gap-4 md:grid-cols-3">
          {[
            ["VPS or VDS?", "A VPS shares a pool of CPU cores; a VDS reserves physical cores for you. Choose VDS when consistent performance under load matters most.", "/blog/vps-vs-vds-which-to-choose"],
            ["Hosting or a server?", "Hosting includes a control panel and we manage the server. Choose a server when you need root access or custom software.", "/knowledge-base"],
            ["Not sure?", "Tell us about your project and an engineer will recommend a plan.", "/contact?topic=sales"],
          ].map(([t, b, h]) => (
            <a key={t} href={h} className="flex flex-col gap-2 rounded-lg border border-line bg-surface p-5 hover:border-primary">
              <h3 className="type-heading-sm text-ink">{t}</h3><p className="type-body-sm text-ink-muted">{b}</p>
            </a>
          ))}
        </div>
      </Section>
      <CtaBand title="Found the right plan?" lead="Order online, or ask our team to size it for you." primary={{ label: "See pricing", href: "/pricing" }} secondary={{ label: "Contact sales", href: "/contact?topic=sales" }} />
    </>
  );
}
