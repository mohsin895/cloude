import type { Metadata, Viewport } from "next";
import { ThemeProvider, ToastProvider, themeInitScript } from "@nelsis/ui";
import { MotionProvider } from "@nelsis/ui/motion";
import { CurrencyProvider } from "@/components/site/CurrencyProvider";
import { ConsentManager } from "@/components/consent/ConsentManager";
import { getTracking } from "@/lib/api/endpoints";
import { SITE_NAME, SITE_URL, TAGLINE } from "@/lib/seo";
import "./globals.css";

export const metadata: Metadata = {
  metadataBase: new URL(SITE_URL),
  title: { default: `${SITE_NAME}: Hosting, Cloud Servers, Domains and Business Email`, template: `%s · ${SITE_NAME}` },
  description: TAGLINE,
  applicationName: SITE_NAME,
  formatDetection: { telephone: false },
};

export const viewport: Viewport = {
  themeColor: [
    { media: "(prefers-color-scheme: light)", color: "#fbfbfd" },
    { media: "(prefers-color-scheme: dark)", color: "#070a1a" },
  ],
};

export default async function RootLayout({ children }: { children: React.ReactNode }) {
  // Tag IDs come from admin settings and are all null while tracking is off (the default). The consent manager then renders nothing.
  const t = await getTracking();
  const tr = t.ok && t.data.enabled ? t.data : null;
  return (
    <html lang="en" suppressHydrationWarning>
      <head>
        <script dangerouslySetInnerHTML={{ __html: themeInitScript }} />
      </head>
      <body>
        <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[var(--z-toast)] focus:rounded-md focus:bg-surface-raised focus:px-4 focus:py-2 focus:elevation-lg">Skip to content</a>
        <ThemeProvider>
          <MotionProvider>
            <CurrencyProvider>
              <ToastProvider>{children}</ToastProvider>
            </CurrencyProvider>
          </MotionProvider>
        </ThemeProvider>
        {tr ? <ConsentManager ids={{ gtm_id: tr.gtm_id, ga4_id: tr.ga4_id, google_ads_id: tr.google_ads_id, meta_pixel_id: tr.meta_pixel_id }} /> : null}
      </body>
    </html>
  );
}
