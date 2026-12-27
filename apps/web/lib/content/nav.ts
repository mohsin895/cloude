import type { IconName } from "@nelsis/ui";
import { productBySlug } from "./products";

export interface NavItem { label: string; href: string; icon: IconName; blurb: string }
export interface NavGroup { id: string; label: string; items: NavItem[]; footer?: { label: string; href: string } }

const p = (slug: string): NavItem => {
  const x = productBySlug[slug]!;
  return { label: x.navLabel, href: `/${x.slug}`, icon: x.icon, blurb: x.navBlurb };
};

export const navGroups: NavGroup[] = [
  { id: "hosting", label: "Hosting", items: ["shared-hosting", "wordpress-hosting", "cloud-hosting", "business-hosting", "reseller-hosting"].map(p), footer: { label: "Compare hosting plans", href: "/compare" } },
  { id: "servers", label: "Servers", items: ["vps-hosting", "vds-hosting", "dedicated-servers", "gpu-servers", "custom-servers"].map(p), footer: { label: "Help me choose a server", href: "/recommend?type=server" } },
  {
    id: "domains", label: "Domains & Email", items: [
      { label: "Domain Registration", href: "/domains", icon: "domain", blurb: "Search and register your name" },
      { label: "Domain Transfer", href: "/domains/transfer", icon: "transfer", blurb: "Move domains in, keep your time" },
      p("business-email"), p("ssl-certificates"),
    ],
  },
  {
    id: "solutions", label: "Solutions", items: [
      p("managed-cloud"),
      { label: "Enterprise Solutions", href: "/enterprise", icon: "building", blurb: "Contracts, SLAs and dedicated teams" },
      p("cdn"), p("backup"),
      { label: "Data Center Locations", href: "/data-centers", icon: "mapPin", blurb: "Where your servers can run" },
    ],
  },
];

export const footerColumns: { title: string; links: { label: string; href: string }[] }[] = [
  { title: "Hosting", links: navGroups[0]!.items.map(({ label, href }) => ({ label, href })) },
  { title: "Servers", links: [...navGroups[1]!.items.map(({ label, href }) => ({ label, href })), { label: "Managed Cloud", href: "/managed-cloud" }] },
  { title: "Domains & services", links: [{ label: "Domain Registration", href: "/domains" }, { label: "Domain Transfer", href: "/domains/transfer" }, { label: "Business Email", href: "/business-email" }, { label: "SSL Certificates", href: "/ssl-certificates" }, { label: "CDN Services", href: "/cdn" }, { label: "Backup Services", href: "/backup" }] },
  { title: "Company", links: [{ label: "About Nelsis Cloud", href: "/about" }, { label: "Enterprise", href: "/enterprise" }, { label: "Data Centers", href: "/data-centers" }, { label: "Blog", href: "/blog" }, { label: "Contact", href: "/contact" }] },
  { title: "Help", links: [{ label: "Pricing", href: "/pricing" }, { label: "Find a Plan", href: "/search" }, { label: "Help Me Choose", href: "/recommend" }, { label: "Compare Plans", href: "/compare" }, { label: "Knowledge Base", href: "/knowledge-base" }, { label: "FAQ", href: "/faq" }, { label: "SLA", href: "/legal/sla" }] },
];

export const legalLinks = [
  { label: "Terms of Service", href: "/legal/terms-of-service" },
  { label: "Privacy Policy", href: "/legal/privacy-policy" },
  { label: "Refund Policy", href: "/legal/refund-policy" },
  { label: "Acceptable Use Policy", href: "/legal/acceptable-use-policy" },
  { label: "SLA", href: "/legal/sla" },
];
