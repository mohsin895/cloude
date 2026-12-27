"use client";
import * as React from "react";
import { cn } from "../../lib/cn";
import { CloudSceneFallback } from "./CloudSceneLazy";
import type { InfraGlobeProps } from "./InfraGlobe";

const InfraGlobe = React.lazy(() => import("./InfraGlobe"));

function capable() {
  if (typeof window === "undefined") return false;
  const nav = navigator as Navigator & { connection?: { saveData?: boolean }; deviceMemory?: number };
  if (nav.connection?.saveData || (nav.deviceMemory ?? 8) < 4 || (nav.hardwareConcurrency ?? 8) < 4) return false;
  try { const c = document.createElement("canvas"); return Boolean(c.getContext("webgl2") || c.getContext("webgl")); } catch { return false; }
}

/** Loads three.js only near the viewport on capable devices; pauses auto-rotation off-screen,
    in hidden tabs and under reduced motion. Same footprint as the static fallback. */
export function InfraGlobeLazy({ className, ...props }: Omit<InfraGlobeProps, "paused">) {
  const ref = React.useRef<HTMLDivElement>(null);
  const [s, set] = React.useState({ load: false, visible: false, reduce: false, tab: true });
  React.useEffect(() => {
    const mq = matchMedia("(prefers-reduced-motion: reduce)");
    const onMq = () => set((x) => ({ ...x, reduce: mq.matches }));
    onMq(); mq.addEventListener("change", onMq);
    let io: IntersectionObserver | undefined;
    if (ref.current && capable()) {
      io = new IntersectionObserver(([e]) => { const v = Boolean(e?.isIntersecting); set((x) => ({ ...x, visible: v, load: x.load || v })); }, { rootMargin: "200px" });
      io.observe(ref.current);
    }
    const onVis = () => set((x) => ({ ...x, tab: document.visibilityState === "visible" }));
    document.addEventListener("visibilitychange", onVis);
    return () => { io?.disconnect(); mq.removeEventListener("change", onMq); document.removeEventListener("visibilitychange", onVis); };
  }, []);
  return (
    <div ref={ref} className={cn("relative", className)}>
      {s.load ? (
        <React.Suspense fallback={<CloudSceneFallback className="absolute inset-0" />}>
          <InfraGlobe className="absolute inset-0" {...props} paused={s.reduce || !s.visible || !s.tab} />
        </React.Suspense>
      ) : <CloudSceneFallback className="absolute inset-0" />}
    </div>
  );
}
