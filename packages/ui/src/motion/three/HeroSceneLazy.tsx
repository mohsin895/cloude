"use client";
import * as React from "react";
import { cn } from "../../lib/cn";
import type { HeroSceneProps } from "./HeroScene";

const HeroScene = React.lazy(() => import("./HeroScene"));

function capable() {
  if (typeof window === "undefined") return false;
  const nav = navigator as Navigator & { connection?: { saveData?: boolean }; deviceMemory?: number };
  if (nav.connection?.saveData || (nav.deviceMemory ?? 8) < 2 || (nav.hardwareConcurrency ?? 8) < 2) return false;
  try { const c = document.createElement("canvas"); return Boolean(c.getContext("webgl2") || c.getContext("webgl")); } catch { return false; }
}

/** Loads three.js after first paint (idle), only on capable devices and not under reduced data. Pauses off-screen
    and in hidden tabs. Phones get the lighter scene. Without WebGL the CSS aurora behind it still shows. */
export function HeroSceneLazy({ className }: { className?: string } & Omit<HeroSceneProps, "paused" | "density">) {
  const ref = React.useRef<HTMLDivElement>(null);
  const [s, set] = React.useState({ load: false, visible: true, reduce: false, tab: true, small: false });
  React.useEffect(() => {
    const mq = matchMedia("(prefers-reduced-motion: reduce)");
    const onMq = () => set((x) => ({ ...x, reduce: mq.matches }));
    onMq(); mq.addEventListener("change", onMq);
    set((x) => ({ ...x, small: window.innerWidth < 768 }));
    let idle: number | undefined;
    let timer: ReturnType<typeof setTimeout> | undefined;
    if (capable()) {
      const go = () => set((x) => ({ ...x, load: true }));
      const w = window as Window & { requestIdleCallback?: (cb: () => void, o?: { timeout: number }) => number };
      if (w.requestIdleCallback) idle = w.requestIdleCallback(go, { timeout: 1500 }); else timer = setTimeout(go, 600);
    }
    const io = ref.current ? new IntersectionObserver(([e]) => set((x) => ({ ...x, visible: Boolean(e?.isIntersecting) })), { rootMargin: "100px" }) : undefined;
    if (ref.current) io?.observe(ref.current);
    const onVis = () => set((x) => ({ ...x, tab: document.visibilityState === "visible" }));
    document.addEventListener("visibilitychange", onVis);
    return () => {
      io?.disconnect(); mq.removeEventListener("change", onMq); document.removeEventListener("visibilitychange", onVis);
      const w = window as Window & { cancelIdleCallback?: (n: number) => void };
      if (idle !== undefined) w.cancelIdleCallback?.(idle);
      if (timer) clearTimeout(timer);
    };
  }, []);
  return (
    <div ref={ref} className={cn("nc-scene-in", className)} aria-hidden="true">
      {s.load ? (
        <React.Suspense fallback={null}>
          <HeroScene className="absolute inset-0" paused={s.reduce || !s.visible || !s.tab} density={s.small ? "low" : "high"} />
        </React.Suspense>
      ) : null}
    </div>
  );
}
