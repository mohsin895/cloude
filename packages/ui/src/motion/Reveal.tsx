"use client";
import * as React from "react";
import { MotionConfig, motion, useReducedMotion } from "motion/react";
import { presets, staggerContainer, fadeUp, type PresetName } from "./presets";

/** Wrap the app once. Honours the OS "reduce motion" setting for every motion component. */
export function MotionProvider({ children }: { children: React.ReactNode }) {
  return <MotionConfig reducedMotion="user">{children}</MotionConfig>;
}

export interface RevealProps {
  children: React.ReactNode;
  preset?: PresetName;
  delay?: number;
  /** Fraction of the element that must be visible before it animates. */
  amount?: number;
  as?: "div" | "section" | "li" | "span" | "article";
  className?: string;
}

/** Animates once when scrolled into view. Content is never hidden for users with reduced motion. */
export function Reveal({ children, preset = "fadeUp", delay = 0, amount = 0.3, as = "div", className }: RevealProps) {
  const reduce = useReducedMotion();
  const Comp = motion[as] as typeof motion.div;
  if (reduce) {
    const Tag = as;
    return <Tag className={className}>{children}</Tag>;
  }
  return (
    <Comp
      className={className}
      variants={presets[preset]}
      initial="hidden"
      whileInView="visible"
      viewport={{ once: true, amount }}
      transition={delay ? { delay } : undefined}
    >
      {children}
    </Comp>
  );
}

/** Staggers its direct <StaggerItem> children as the group enters the viewport. */
export function Stagger({ children, stagger = 0.06, className, as = "div" }: { children: React.ReactNode; stagger?: number; className?: string; as?: "div" | "ul" | "section" }) {
  const reduce = useReducedMotion();
  const Comp = motion[as] as typeof motion.div;
  if (reduce) {
    const Tag = as;
    return <Tag className={className}>{children}</Tag>;
  }
  return (
    <Comp className={className} variants={staggerContainer(stagger)} initial="hidden" whileInView="visible" viewport={{ once: true, amount: 0.2 }}>
      {children}
    </Comp>
  );
}

export function StaggerItem({ children, className, as = "div" }: { children: React.ReactNode; className?: string; as?: "div" | "li" | "article" }) {
  const Comp = motion[as] as typeof motion.div;
  return (
    <Comp className={className} variants={fadeUp}>
      {children}
    </Comp>
  );
}

/** Counts up to a number when visible (KPIs, uptime). Renders the final value immediately under reduced motion. */
export function CountUp({ value, decimals = 0, prefix = "", suffix = "", durationMs = 1200, className }: { value: number; decimals?: number; prefix?: string; suffix?: string; durationMs?: number; className?: string }) {
  const reduce = useReducedMotion();
  const ref = React.useRef<HTMLSpanElement>(null);
  // Server and first client render show the final value (no hydration mismatch, correct without JS).
  const [shown, setShown] = React.useState(value);
  React.useEffect(() => {
    if (reduce) { setShown(value); return; }
    const el = ref.current;
    if (!el) return;
    setShown(0);
    let raf = 0;
    const io = new IntersectionObserver(([e]) => {
      if (!e?.isIntersecting) return;
      io.disconnect();
      const start = performance.now();
      const tick = (t: number) => {
        const p = Math.min(1, (t - start) / durationMs);
        setShown(value * (1 - Math.pow(1 - p, 3)));
        if (p < 1) raf = requestAnimationFrame(tick);
      };
      raf = requestAnimationFrame(tick);
    }, { threshold: 0.4 });
    io.observe(el);
    return () => { io.disconnect(); cancelAnimationFrame(raf); };
  }, [value, durationMs, reduce]);
  return (
    <span ref={ref} className={className}>
      <span aria-hidden="true">{prefix}{shown.toFixed(decimals)}{suffix}</span>
      <span className="sr-only">{prefix}{value.toFixed(decimals)}{suffix}</span>
    </span>
  );
}
