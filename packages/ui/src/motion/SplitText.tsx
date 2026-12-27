"use client";
import * as React from "react";
import { motion, useReducedMotion } from "motion/react";

/** Word-by-word headline reveal when scrolled into view. Plain text for reduced motion; the full
    sentence stays in one aria-label so screen readers read it normally. */
export function SplitText({ text, className, delay = 0, as = "span" }: { text: string; className?: string; delay?: number; as?: "span" | "div" }) {
  const reduce = useReducedMotion();
  const Tag = as;
  if (reduce) return <Tag className={className}>{text}</Tag>;
  const words = text.split(" ");
  return (
    <Tag className={className}>
      <motion.span
        aria-label={text}
        style={{ display: "inline" }}
        initial="hidden"
        whileInView="visible"
        viewport={{ once: true, amount: 0.6 }}
        transition={{ staggerChildren: 0.05, delayChildren: delay }}
      >
        {words.map((w, i) => (
          <span key={i} aria-hidden="true" style={{ display: "inline-block", overflow: "hidden", verticalAlign: "bottom", paddingBottom: "0.12em", marginBottom: "-0.12em" }}>
            <motion.span
              style={{ display: "inline-block", willChange: "transform" }}
              variants={{ hidden: { y: "110%", opacity: 0 }, visible: { y: 0, opacity: 1, transition: { duration: 0.6, ease: [0, 0, 0, 1] } } }}
            >
              {w}{i < words.length - 1 ? "\u00A0" : ""}
            </motion.span>
          </span>
        ))}
      </motion.span>
    </Tag>
  );
}
