"use client";
import * as React from "react";
import { motion, useScroll, useSpring, useTransform, useReducedMotion } from "motion/react";

/** Thin brand-coloured reading progress bar pinned to the top of the viewport. */
export function ScrollProgress() {
  const reduce = useReducedMotion();
  const { scrollYProgress } = useScroll();
  const x = useSpring(scrollYProgress, { stiffness: 120, damping: 24, mass: 0.2 });
  if (reduce) return null;
  return <motion.div aria-hidden="true" className="nc-scroll-progress" style={{ scaleX: x }} />;
}

/** Moves its children at a different speed than the page for a sense of depth. */
export function Parallax({ children, className, offset = 60 }: { children: React.ReactNode; className?: string; offset?: number }) {
  const reduce = useReducedMotion();
  const ref = React.useRef<HTMLDivElement>(null);
  const { scrollYProgress } = useScroll({ target: ref, offset: ["start end", "end start"] });
  const y = useTransform(scrollYProgress, [0, 1], [offset, -offset]);
  if (reduce) return <div className={className}>{children}</div>;
  return <div ref={ref} className={className}><motion.div style={{ y }}>{children}</motion.div></div>;
}
