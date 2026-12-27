"use client";
import * as React from "react";

/* GSAP is reserved for cinematic, scroll-linked marketing sequences (hero, product tours).
   It is loaded on demand, scoped to one container, cleaned up on unmount, and skipped entirely
   when the user prefers reduced motion (the static end state is shown instead). */

type GsapModule = typeof import("gsap");
type Gsap = GsapModule["gsap"];
type ScrollTriggerT = typeof import("gsap/ScrollTrigger")["ScrollTrigger"];

export interface GsapApi {
  gsap: Gsap;
  ScrollTrigger: ScrollTriggerT;
  /** The scoped container. Use selectors relative to it: q(".hero-title") */
  q: (selector: string) => Element[];
}

/**
 * const ref = useGsapTimeline<HTMLDivElement>(({ gsap, q }) => {
 *   gsap.timeline({ scrollTrigger: { trigger: ref.current, start: "top 70%" } })
 *     .from(q(".line"), { y: 24, opacity: 0, stagger: 0.08 });
 * });
 */
export function useGsapTimeline<T extends HTMLElement>(build: (api: GsapApi) => void | (() => void), deps: React.DependencyList = []) {
  const ref = React.useRef<T>(null);
  React.useEffect(() => {
    const el = ref.current;
    if (!el) return;
    if (matchMedia("(prefers-reduced-motion: reduce)").matches) return;
    let ctx: { revert: () => void } | undefined;
    let cancelled = false;
    (async () => {
      const [{ gsap }, { ScrollTrigger }] = await Promise.all([import("gsap"), import("gsap/ScrollTrigger")]);
      if (cancelled) return;
      gsap.registerPlugin(ScrollTrigger);
      gsap.defaults({ ease: "power3.out", duration: 0.9 });
      ctx = gsap.context(() => {
        build({ gsap, ScrollTrigger, q: (s) => Array.from(el.querySelectorAll(s)) });
      }, el);
    })();
    return () => {
      cancelled = true;
      ctx?.revert();
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, deps);
  return ref;
}
