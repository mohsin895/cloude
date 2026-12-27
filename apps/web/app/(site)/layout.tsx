import { getSiteConfig, getTracking } from "@/lib/api/endpoints";
import { SiteHeader } from "@/components/site/SiteHeader";
import { SiteFooter } from "@/components/site/SiteFooter";
import { DemoBanner } from "@/components/site/DemoBanner";
import { JsonLd } from "@/components/site/JsonLd";
import { ChatWidget } from "@/components/support/ChatWidget";
import { organizationLd, websiteLd } from "@/lib/seo";

export default async function SiteLayout({ children }: { children: React.ReactNode }) {
  const site = await getSiteConfig();
  const config = site.ok ? site.data : null;
  const t = await getTracking();
  const trackingOn = t.ok && t.data.enabled && Boolean(t.data.gtm_id || t.data.ga4_id || t.data.google_ads_id || t.data.meta_pixel_id);
  return (
    <>
      <JsonLd data={[organizationLd(config?.social.map((s) => s.url) ?? [], config?.support.email), websiteLd()]} />
      {site.ok && site.demo ? <DemoBanner /> : null}
      <SiteHeader />
      <main id="main">{children}</main>
      <SiteFooter site={config} trackingOn={trackingOn} />
      <ChatWidget />
    </>
  );
}
