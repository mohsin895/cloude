"use client";
import * as React from "react";
import Link from "next/link";
import { Badge, Icon } from "@nelsis/ui";
import { useGsapTimeline } from "@nelsis/ui/motion";
import { InfraGlobeLazy, HeroSceneLazy, type GlobeMarker } from "@nelsis/ui/three";
import type { Location } from "@/lib/api/types";
import { DomainSearch } from "@/components/site/DomainSearch";

export function HomeHero({ locations }: { locations: Location[] }) {
  const markers: GlobeMarker[] = locations.map((l) => ({ code: l.code, lat: l.lat, lon: l.lon, live: l.status === "live", label: l.city }));
  const [selected, setSelected] = React.useState<string | undefined>(undefined);
  const current = locations.find((l) => l.code === selected);

  const ref = useGsapTimeline<HTMLElement>(({ gsap, q }) => {
    gsap.timeline({ delay: 0.05 })
      .from(q(".hh-eyebrow"), { y: 10, opacity: 0, duration: 0.5 })
      .from(q(".hh-line"), { yPercent: 105, duration: 0.9, stagger: 0.08 }, "-=0.25")
      .from(q(".hh-copy, .hh-search, .hh-links"), { y: 14, opacity: 0, duration: 0.6, stagger: 0.08 }, "-=0.55")
      .from(q(".hh-globe"), { opacity: 0, duration: 1.4, ease: "power2.out" }, 0.15);
    // Scroll-scrubbed exit: copy drifts up and fades, the globe dims, the 3D backdrop sinks and orbits.
    const trigger = { trigger: ".hh-stage", start: "top top", end: "bottom top", scrub: 0.6 } as const;
    gsap.to(q(".hh-copy-col"), { yPercent: -10, opacity: 0.25, ease: "none", scrollTrigger: trigger });
    // No transforms on the globe's ancestors: its WebGL canvas measures its box and would distort.
    gsap.to(q(".hh-globe"), { opacity: 0.3, ease: "none", scrollTrigger: trigger });
    gsap.to(q(".hh-bg"), { yPercent: 18, ease: "none", scrollTrigger: trigger });
  });

  return (
    <section ref={ref} className="relative overflow-hidden" aria-labelledby="home-title">
      <div className="hh-bg absolute inset-0" aria-hidden="true">
        <div className="nc-aurora"><i /></div>
        <HeroSceneLazy className="absolute inset-0" />
      </div>
      <div className="nc-gridlines pointer-events-none absolute inset-0" aria-hidden="true" />
      <div className="pointer-events-none absolute -top-40 right-[-10%] h-[640px] w-[640px] rounded-full opacity-40 blur-3xl" style={{ background: "radial-gradient(closest-side, var(--accent), transparent)" }} aria-hidden="true" />
      <div className="hh-stage relative mx-auto grid max-w-[1200px] items-center gap-10 px-4 pb-16 pt-12 md:pb-24 md:pt-16 lg:grid-cols-[1.05fr_1fr]">
        <div className="hh-copy-col flex flex-col gap-6">
          <div className="hh-eyebrow"><Badge tone="primary" dot>Hosting · Cloud servers · Domains · Email</Badge></div>
          <h1 id="home-title" className="type-display-lg sm:type-display-xl xl:type-display-2xl text-ink">
            <span className="block overflow-hidden pb-1"><span className="hh-line block">Beyond hosting.</span></span>
            <span className="block overflow-hidden pb-1"><span className="hh-line nc-gradient-text block">Complete cloud</span></span>
            <span className="block overflow-hidden pb-1"><span className="hh-line block">infrastructure.</span></span>
          </h1>
          <p className="hh-copy type-body-lg max-w-[540px] text-ink-muted">
            Websites, VPS, GPU and dedicated servers, domains and business email under one account. Billed in taka or dollars, supported by engineers in English and Bangla.
          </p>
          <DomainSearch className="hh-search max-w-[560px]" />
          <ul className="hh-links flex flex-wrap gap-2">
            {[["Web hosting", "/shared-hosting", "hosting"], ["VPS", "/vps-hosting", "vps"], ["GPU servers", "/gpu-servers", "gpu"], ["Business email", "/business-email", "email"]].map(([l, h, i]) => (
              <li key={h}><Link href={h} className="type-label inline-flex items-center gap-2 rounded-full border border-line bg-surface/70 px-3 py-1.5 text-ink-muted hover:border-primary hover:text-ink"><Icon name={i as "vps"} size="sm" />{l}</Link></li>
            ))}
          </ul>
        </div>
        <div className="hh-globe flex flex-col items-center gap-4">
          <InfraGlobeLazy className="aspect-square w-full max-w-[520px] cursor-grab active:cursor-grabbing" markers={markers} selected={selected} onSelect={setSelected} />
          {locations.length ? (
            <div className="flex w-full max-w-[520px] flex-col items-center gap-2">
              <div role="group" aria-label="Show a data center location on the globe" className="flex flex-wrap justify-center gap-1.5">
                {locations.map((l) => (
                  <button key={l.code} type="button" aria-pressed={selected === l.code} onClick={() => setSelected(l.code)}
                    className={`type-label inline-flex items-center gap-1.5 rounded-full border px-3 py-1 transition-colors ${selected === l.code ? "border-primary bg-primary-soft text-primary-soft-ink" : "border-line bg-surface/70 text-ink-muted hover:text-ink"}`}>
                    <span className={`size-1.5 rounded-full ${l.status === "live" ? "bg-success" : "bg-warning"}`} aria-hidden="true" />{l.city}
                  </button>
                ))}
              </div>
              <p aria-live="polite" className="type-body-sm min-h-5 text-center text-ink-muted">
                {current ? <>{current.city}, {current.country} · {current.status === "live" ? "Live" : "Coming soon"} · {current.products.length} product{current.products.length === 1 ? "" : "s"}</> : "Drag the globe or choose a location."}
              </p>
            </div>
          ) : null}
        </div>
      </div>
    </section>
  );
}
