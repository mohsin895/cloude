"use client";
import * as React from "react";
import Link from "next/link";
import { Icon, cn, type IconName } from "@nelsis/ui";

/* Interactive infrastructure visualization: the path a visitor's request takes through the
   platform. Choose a layer to see what it does and which products live there. Keyboard: the
   layers are a radio group (arrow keys move). Packet animation stops under reduced motion. */

const layers: { id: string; label: string; icon: IconName; title: string; body: string; products: { label: string; href: string }[] }[] = [
  { id: "edge", label: "Edge", icon: "cdn", title: "DNS and edge delivery", body: "Your domain resolves through DNS, and static files can be served from CDN edge locations close to the visitor, so the origin server only handles what has to be dynamic.", products: [{ label: "Domains", href: "/domains" }, { label: "CDN Services", href: "/cdn" }] },
  { id: "security", label: "Security", icon: "ssl", title: "Encryption and protection", body: "HTTPS is on by default with automatically renewed certificates. Account access is protected with two-factor authentication, and every action in the portal is logged.", products: [{ label: "SSL Certificates", href: "/ssl-certificates" }] },
  { id: "compute", label: "Compute", icon: "cpu", title: "Hosting and servers", body: "Your application runs on the tier that fits it: managed hosting, a VPS with root access, a VDS with reserved cores, single-tenant dedicated hardware or GPU servers.", products: [{ label: "Cloud Hosting", href: "/cloud-hosting" }, { label: "VPS", href: "/vps-hosting" }, { label: "Dedicated", href: "/dedicated-servers" }, { label: "GPU", href: "/gpu-servers" }] },
  { id: "data", label: "Data", icon: "storage", title: "Storage and backups", body: "Sites and databases sit on NVMe storage. Backups are kept away from the server they protect, encrypted, and restorable from the portal.", products: [{ label: "Backup Services", href: "/backup" }] },
  { id: "ops", label: "Operations", icon: "activity", title: "Monitoring and people", body: "Services are monitored, provisioning is automated through provider APIs, and engineers are a ticket away. Managed Cloud hands the day-to-day operations to our team.", products: [{ label: "Managed Cloud", href: "/managed-cloud" }, { label: "Enterprise", href: "/enterprise" }] },
];

export function InfraStack() {
  const [active, setActive] = React.useState("compute");
  const refs = React.useRef<(HTMLButtonElement | null)[]>([]);
  const idx = layers.findIndex((l) => l.id === active);
  const cur = layers[idx]!;
  const onKey = (e: React.KeyboardEvent, i: number) => {
    const n = e.key === "ArrowDown" || e.key === "ArrowRight" ? (i + 1) % layers.length : e.key === "ArrowUp" || e.key === "ArrowLeft" ? (i - 1 + layers.length) % layers.length : -1;
    if (n < 0) return;
    e.preventDefault();
    setActive(layers[n]!.id);
    refs.current[n]?.focus();
  };

  return (
    <div className="grid items-center gap-8 lg:grid-cols-[1.1fr_1fr]">
      <div className="relative">
        <div role="radiogroup" aria-label="Infrastructure layer" className="relative flex flex-col gap-3">
          <div aria-hidden="true" className="absolute bottom-6 left-[27px] top-6 w-px bg-line">
            <span className="nc-packet absolute left-[-3px] size-[7px] rounded-full bg-accent" />
          </div>
          {layers.map((l, i) => {
            const on = l.id === active;
            return (
              <button
                key={l.id}
                ref={(el) => { refs.current[i] = el; }}
                type="button"
                role="radio"
                aria-checked={on}
                tabIndex={on ? 0 : -1}
                onClick={() => setActive(l.id)}
                onKeyDown={(e) => onKey(e, i)}
                className={cn(
                  "group relative flex items-center gap-4 rounded-xl border p-3 text-left transition-[background-color,border-color,box-shadow,transform] duration-[var(--duration-base)]",
                  on ? "border-primary bg-surface elevation-glow" : "border-line bg-surface/70 hover:border-line-strong hover:bg-surface",
                )}
                style={{ marginLeft: `${i * 4}%`, marginRight: `${(layers.length - 1 - i) * 4}%` }}
              >
                <span className={cn("relative z-[1] inline-flex size-10 shrink-0 items-center justify-center rounded-lg border", on ? "border-primary bg-primary text-primary-ink" : "border-line bg-surface-sunken text-primary")}>
                  <Icon name={l.icon} size="lg" />
                </span>
                <span className="flex flex-1 flex-col">
                  <span className="type-overline text-ink-subtle">Layer {i + 1}</span>
                  <span className="type-heading-sm text-ink">{l.label}</span>
                </span>
                <span className="hidden gap-1 sm:flex" aria-hidden="true">
                  {Array.from({ length: 4 }, (_, k) => <span key={k} className={cn("h-6 w-1.5 rounded-full", on ? "bg-accent" : "bg-line", on && "motion-safe:animate-pulse")} style={{ animationDelay: `${k * 150}ms` }} />)}
                </span>
              </button>
            );
          })}
        </div>
      </div>
      <div aria-live="polite" className="nc-glass rounded-2xl p-6 elevation-md md:p-8">
        <span className="inline-flex size-12 items-center justify-center rounded-xl bg-primary-soft text-primary-soft-ink"><Icon name={cur.icon} size="xl" /></span>
        <h3 className="type-heading-lg mt-5 text-ink">{cur.title}</h3>
        <p className="type-body-md mt-3 text-ink-muted">{cur.body}</p>
        <ul className="mt-6 flex flex-wrap gap-2">
          {cur.products.map((p) => (
            <li key={p.href}><Link href={p.href} className="type-label inline-flex items-center gap-1.5 rounded-full border border-line bg-surface px-3 py-1.5 text-ink hover:border-primary">{p.label}<Icon name="arrowRight" size="xs" /></Link></li>
          ))}
        </ul>
      </div>
    </div>
  );
}
