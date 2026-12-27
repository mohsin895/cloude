import type { Metadata } from "next";
import { getCategories, getLocations } from "@/lib/api/endpoints";
import { pageMetadata } from "@/lib/seo";
import { PageHero } from "@/components/site/PageHero";
import { Section, SectionHeader } from "@/components/site/Section";
import { WorldMap, LocationList } from "@/components/site/WorldMap";
import { ApiUnavailable } from "@/components/site/ApiUnavailable";
import { FeatureGrid } from "@/components/site/FeatureGrid";
import { CtaBand } from "@/components/site/CtaBand";

export const revalidate = 3600;
export const metadata: Metadata = pageMetadata({
  title: "Data Center Locations",
  description: "Where you can deploy NELSIS CLOUD hosting and servers: live locations, products available in each, and locations coming soon.",
  path: "/data-centers",
});

const regionNames: Record<string, string> = { asia: "Asia", europe: "Europe", "north-america": "North America", "south-america": "South America", oceania: "Oceania", africa: "Africa", "middle-east": "Middle East" };

export default async function DataCentersPage() {
  const [locations, cats] = await Promise.all([getLocations(), getCategories()]);
  const names = Object.fromEntries((cats.ok ? cats.data : []).map((c) => [c.slug, c.name]));
  const locs = locations.ok ? locations.data : [];
  const byRegion = [...new Set(locs.map((l) => l.region))].map((r) => ({ region: r, items: locs.filter((l) => l.region === r) }));
  return (
    <>
      <PageHero crumbs={[{ name: "Data Center Locations", path: "/data-centers" }]} eyebrow="Infrastructure" title="Run your services close to the people who use them" lead="Choose a location at checkout. Each location lists the products it supports; more are added as we expand." illustration="globe" />
      <Section tone="deep" labelledBy="map-t">
        <h2 id="map-t" className="sr-only">Map of locations</h2>
        {locations.ok ? <WorldMap locations={locs} className="h-auto w-full" /> : <ApiUnavailable what="Location data" />}
      </Section>
      {byRegion.map(({ region, items }, i) => (
        <Section key={region} tone={i % 2 ? "subtle" : "default"} labelledBy={`r-${region}`}>
          <SectionHeader id={`r-${region}`} title={regionNames[region] ?? region} />
          <LocationList locations={items} categoryNames={names} />
        </Section>
      ))}
      <Section tone="subtle" labelledBy="choose-t">
        <SectionHeader id="choose-t" eyebrow="Choosing a location" title="What to consider" />
        <FeatureGrid items={[
          { icon: "performance", title: "Latency", body: "Pick the location nearest most of your users; every round trip is shorter." },
          { icon: "legal", title: "Data residency", body: "Some industries must keep data in specific countries. Check your obligations." },
          { icon: "cdn", title: "Global audience", body: "Use one location plus our CDN to serve visitors worldwide." },
        ]} />
      </Section>
      <CtaBand title="Need a location we don't list yet?" lead="Tell us where your users are. Enterprise deployments can be arranged in additional regions." primary={{ label: "Contact sales", href: "/contact?topic=enterprise" }} />
    </>
  );
}
