"use client";
import * as React from "react";
import { cn } from "../lib/cn";

/** Pointer-driven 3D tilt with a moving spotlight. Pure CSS transforms (no layout), disabled for touch
    and reduced motion, so cards stay plain and fast there. Keyboard focus lights the card the same way. */
export function Tilt3D({ children, className, max = 7, as: Tag = "div" }: { children: React.ReactNode; className?: string; max?: number; as?: "div" | "li" }) {
  const ref = React.useRef<HTMLDivElement & HTMLLIElement>(null);
  const enabled = React.useRef(false);
  React.useEffect(() => { enabled.current = matchMedia("(hover: hover) and (pointer: fine) and (prefers-reduced-motion: no-preference)").matches; }, []);
  const move = (e: React.PointerEvent) => {
    const el = ref.current;
    if (!el || !enabled.current) return;
    const r = el.getBoundingClientRect();
    const x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
    el.style.setProperty("--tx", `${((0.5 - y) * max).toFixed(2)}deg`);
    el.style.setProperty("--ty", `${((x - 0.5) * max).toFixed(2)}deg`);
    el.style.setProperty("--mx", `${(x * 100).toFixed(1)}%`);
    el.style.setProperty("--my", `${(y * 100).toFixed(1)}%`);
  };
  const reset = () => { const el = ref.current; if (el) { el.style.setProperty("--tx", "0deg"); el.style.setProperty("--ty", "0deg"); } };
  return (
    <Tag ref={ref as never} className={cn("nc-tilt", className)} onPointerMove={move} onPointerLeave={reset}>
      {children}
    </Tag>
  );
}
