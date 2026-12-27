import * as React from "react";
import {
  Server, Cpu, Globe, Mail, ShieldCheck, Database, HardDrive, Cloud, Gauge, Network, Lock, KeyRound, CreditCard,
  Receipt, Wallet, LifeBuoy, Bell, Settings, Users, LayoutDashboard, Activity, Power, RotateCw, Terminal, Plus,
  Search, ChevronRight, ArrowRight, Check, X, Copy, ExternalLink, Download, Upload, Zap, Layers, Box, MapPin, Sparkles, Bot, Quote,
  Phone, Clock, Building2, FileText, BookOpen, CircleHelp, Newspaper, Scale, ChevronDown, Menu, ArrowUpRight, Fingerprint, ScanSearch,
  Wrench, MessageSquare, ShieldAlert, ArrowLeftRight, Receipt as ReceiptIcon, Server as ServerIcon, ShoppingCart, Trash2, Package, type LucideIcon,
} from "lucide-react";
import { cn } from "../lib/cn";

/* Icon system
   - Base set: Lucide (ISC licence), 24px grid, 1.75 stroke, round caps.
   - Custom NELSIS glyphs follow the same grid and stroke so they sit beside Lucide icons.
   - Sizes are tokens: xs 14 · sm 16 · md 18 · lg 20 · xl 24.
   - Decorative by default (aria-hidden). Pass `label` when the icon carries meaning on its own. */

export const iconSizes = { xs: 14, sm: 16, md: 18, lg: 20, xl: 24 } as const;
export type IconSize = keyof typeof iconSizes;

type GlyphProps = React.SVGProps<SVGSVGElement> & { size?: number | string; strokeWidth?: number | string };

function glyph(name: string, paths: React.ReactNode) {
  const C = React.forwardRef<SVGSVGElement, GlyphProps>(function Glyph({ size = 24, strokeWidth = 1.75, ...props }, ref) {
    return (
      <svg ref={ref} xmlns="http://www.w3.org/2000/svg" width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={strokeWidth} strokeLinecap="round" strokeLinejoin="round" {...props}>
        {paths}
      </svg>
    );
  });
  C.displayName = name;
  return C as unknown as LucideIcon;
}

/** GPU card: board with two fans and a bracket. */
export const GpuIcon = glyph("GpuIcon", (
  <>
    <rect x="2" y="6" width="18" height="11" rx="2" />
    <circle cx="7.5" cy="11.5" r="2.5" />
    <circle cx="14.5" cy="11.5" r="2.5" />
    <path d="M20 9h2v5h-2M5 17v2M9 17v2M13 17v2" />
  </>
));

/** VDS: a server with a dedicated core marker. */
export const VdsIcon = glyph("VdsIcon", (
  <>
    <rect x="3" y="3" width="18" height="8" rx="2" />
    <rect x="3" y="13" width="18" height="8" rx="2" />
    <path d="M7 7h.01M7 17h.01" />
    <rect x="14" y="5" width="4" height="4" rx="0.5" />
  </>
));

/** Cloud node: cloud outline with a connected node, for managed cloud and regions. */
export const CloudNodeIcon = glyph("CloudNodeIcon", (
  <>
    <path d="M7 15a4 4 0 0 1-.6-7.96A5.5 5.5 0 0 1 17 8a3.5 3.5 0 0 1 .5 7H7Z" />
    <path d="M12 15v3" />
    <circle cx="12" cy="20" r="1.5" />
  </>
));

/** Dedicated server rack unit. */
export const DedicatedIcon = glyph("DedicatedIcon", (
  <>
    <rect x="4" y="2" width="16" height="20" rx="2" />
    <path d="M8 6h8M8 10h8M8 14h8" />
    <path d="M8 18h.01M11 18h.01" />
  </>
));

/** Registry: one name for every icon the product uses, so swaps happen in one place. */
export const icons = {
  // products (map 1:1 to Phase 00 product types)
  hosting: Layers,
  wordpress: Globe,
  vps: Server,
  vds: VdsIcon,
  dedicated: DedicatedIcon,
  gpu: GpuIcon,
  cloud: CloudNodeIcon,
  domain: Globe,
  email: Mail,
  ssl: ShieldCheck,
  backup: HardDrive,
  cdn: Zap,
  storage: Database,
  network: Network,
  // portal navigation
  dashboard: LayoutDashboard,
  services: Box,
  billing: Receipt,
  wallet: Wallet,
  payment: CreditCard,
  support: LifeBuoy,
  notifications: Bell,
  settings: Settings,
  team: Users,
  apiKey: KeyRound,
  security: Lock,
  // server actions & state
  cpu: Cpu,
  performance: Gauge,
  activity: Activity,
  power: Power,
  reboot: RotateCw,
  console: Terminal,
  cloudGeneric: Cloud,
  // generic UI
  add: Plus,
  search: Search,
  chevronRight: ChevronRight,
  arrowRight: ArrowRight,
  check: Check,
  close: X,
  copy: Copy,
  external: ExternalLink,
  download: Download,
  upload: Upload,
  layers: Layers,
  receipt: ReceiptIcon,
  cart: ShoppingCart,
  trash: Trash2,
  order: Package,
  server: ServerIcon,
  mapPin: MapPin,
  ai: Sparkles,
  bot: Bot,
  quote: Quote,
  phone: Phone,
  clock: Clock,
  building: Building2,
  document: FileText,
  book: BookOpen,
  help: CircleHelp,
  news: Newspaper,
  legal: Scale,
  chevronDown: ChevronDown,
  menu: Menu,
  arrowUpRight: ArrowUpRight,
  fingerprint: Fingerprint,
  scan: ScanSearch,
  wrench: Wrench,
  chat: MessageSquare,
  alert: ShieldAlert,
  transfer: ArrowLeftRight,
} satisfies Record<string, LucideIcon>;

export type IconName = keyof typeof icons;

export interface IconProps extends Omit<React.SVGProps<SVGSVGElement>, "ref"> {
  name: IconName;
  size?: IconSize;
  /** Accessible name; omit for decorative icons next to visible text. */
  label?: string;
}

export function Icon({ name, size = "md", label, className, ...props }: IconProps) {
  const C = icons[name] as React.ComponentType<GlyphProps>;
  const px = iconSizes[size];
  return (
    <C
      size={px}
      strokeWidth={px <= 16 ? 2 : 1.75}
      aria-hidden={label ? undefined : true}
      aria-label={label}
      role={label ? "img" : undefined}
      focusable="false"
      className={cn("shrink-0", className)}
      {...props}
    />
  );
}
