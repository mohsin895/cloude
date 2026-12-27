import type { Transition, Variants } from "motion/react";
import { duration as ms, easing } from "../tokens/tokens.generated";

/* Motion principles
   1. Motion explains change (where did it come from, where did it go). It never decorates idle UI.
   2. UI motion: 140–360ms. Cinematic (marketing only): up to 900ms, once per section.
   3. Enter with `enter` easing, exit faster with `exit` easing; exits are ~70% of the enter duration.
   4. Move ≤ 24px. Scale between 0.96 and 1. No rotation on UI.
   5. Reduced motion: transforms are dropped, opacity fades remain (MotionProvider sets reducedMotion="user"). */

export const duration = {
  instant: ms.instant / 1000,
  fast: ms.fast / 1000,
  base: ms.base / 1000,
  slow: ms.slow / 1000,
  cinematic: ms.cinematic / 1000,
} as const;

export const ease = easing;

export const transition = {
  fast: { duration: duration.fast, ease: ease.standard },
  base: { duration: duration.base, ease: ease.enter },
  slow: { duration: duration.slow, ease: ease.enter },
  exit: { duration: duration.fast, ease: ease.exit },
  spring: { type: "spring", stiffness: 420, damping: 34, mass: 0.8 },
  cinematic: { duration: duration.cinematic, ease: ease.enter },
} satisfies Record<string, Transition>;

export const fadeIn: Variants = {
  hidden: { opacity: 0 },
  visible: { opacity: 1, transition: transition.base },
  exit: { opacity: 0, transition: transition.exit },
};

export const fadeUp: Variants = {
  hidden: { opacity: 0, y: 16 },
  visible: { opacity: 1, y: 0, transition: transition.slow },
  exit: { opacity: 0, y: 8, transition: transition.exit },
};

export const scaleIn: Variants = {
  hidden: { opacity: 0, scale: 0.96 },
  visible: { opacity: 1, scale: 1, transition: transition.base },
  exit: { opacity: 0, scale: 0.98, transition: transition.exit },
};

export const slideInRight: Variants = {
  hidden: { opacity: 0, x: 24 },
  visible: { opacity: 1, x: 0, transition: transition.slow },
  exit: { opacity: 0, x: 24, transition: transition.exit },
};

export const blurIn: Variants = {
  hidden: { opacity: 0, filter: "blur(8px)" },
  visible: { opacity: 1, filter: "blur(0px)", transition: transition.cinematic },
};

export const staggerContainer = (stagger = 0.06, delayChildren = 0): Variants => ({
  hidden: {},
  visible: { transition: { staggerChildren: stagger, delayChildren } },
});

export const hoverLift = {
  whileHover: { y: -2, transition: transition.fast },
  whileTap: { y: 0, scale: 0.99, transition: transition.fast },
};

export const presets = { fadeIn, fadeUp, scaleIn, slideInRight, blurIn } as const;
export type PresetName = keyof typeof presets;
