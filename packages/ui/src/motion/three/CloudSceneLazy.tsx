"use client";
import * as React from "react";
import { cn } from "../../lib/cn";

const CloudScene = React.lazy(() => import("./CloudScene"));

/** Static stand-in shown while the 3D scene loads, and permanently on low-end devices,
    Save-Data, no WebGL, or reduced motion. Keeps layout identical (no shift). */
export function CloudSceneFallback({ className }: { className?: string }) {
  return (
    <div className={cn("relative overflow-hidden", className)} aria-hidden="true">
      <div className="absolute inset-[12%] rounded-full border border-line-glass" />
      <div className="absolute inset-[24%] rounded-full border border-line-glass" />
      <div
        className="absolute inset-[18%] rounded-full opacity-60"
        style={{ background: "radial-gradient(circle at 35% 30%, color-mix(in oklab, var(--accent) 35%, transparent), transparent 60%)" }}
      />
    </div>
  );
}

function canRender3D() {
  if (typeof window === "undefined") return false;
  const nav = navigator as Navigator & { connection?: { saveData?: boolean }; deviceMemory?: number };
  if (nav.connection?.saveData) return false;
  if ((nav.deviceMemory ?? 8) < 4) return false;
  if ((nav.hardwareConcurrency ?? 8) < 4) return false;
  try {
    const c = document.createElement("canvas");
    return Boolean(c.getContext("webgl2") || c.getContext("webgl"));
  } catch {
    return false;
  }
}

/** Loads three.js only when the container is near the viewport and the device can afford it. */
export function CloudSceneLazy({ className }: { className?: string }) {
  const ref = React.useRef<HTMLDivElement>(null);
  const [state, setState] = React.useState<{ load: boolean; visible: boolean; reduce: boolean; tab: boolean }>({ load: false, visible: false, reduce: false, tab: true });

  React.useEffect(() => {
    const mq = matchMedia("(prefers-reduced-motion: reduce)");
    const onMq = () => setState((s) => ({ ...s, reduce: mq.matches }));
    onMq();
    mq.addEventListener("change", onMq);
    const ok = canRender3D();
    const el = ref.current;
    let io: IntersectionObserver | undefined;
    if (el && ok) {
      io = new IntersectionObserver(([e]) => {
        const v = Boolean(e?.isIntersecting);
        setState((s) => ({ ...s, visible: v, load: s.load || v }));
      }, { rootMargin: "200px" });
      io.observe(el);
    }
    const onVis = () => setState((s) => ({ ...s, tab: document.visibilityState === "visible" }));
    document.addEventListener("visibilitychange", onVis);
    return () => { io?.disconnect(); mq.removeEventListener("change", onMq); document.removeEventListener("visibilitychange", onVis); };
  }, []);

  return (
    <div ref={ref} className={cn("relative", className)}>
      {state.load ? (
        <React.Suspense fallback={<CloudSceneFallback className="absolute inset-0" />}>
          <CloudScene className="absolute inset-0" paused={state.reduce || !state.visible || !state.tab} />
        </React.Suspense>
      ) : (
        <CloudSceneFallback className="absolute inset-0" />
      )}
    </div>
  );
}
