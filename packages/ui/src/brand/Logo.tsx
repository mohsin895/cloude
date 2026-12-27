import * as React from "react";
import { cn } from "../lib/cn";

/* Logo integration
   The official Nelsis Limited logo file is supplied by Nelsis (e.g. Nelsis-LTD-Logo-V2.png → export as SVG).
   Pass it via `mark` (light + dark variants). Until the file is added, the component renders the
   typographic lockup only: no invented symbol stands in for the real mark.

   Clear space: at least the cap height of "N" on every side.
   Minimum size: 20px mark height on screen, 96px lockup width.
   `image` renders the supplied full lockup (symbol + wordmark) as a light/dark image pair and replaces the typographic fallback.
   Never recolour the mark outside the provided light/dark variants, stretch it, or place it on busy imagery
   without a glass or solid backing. */

export interface LogoProps {
  /** Official mark, e.g. { light: "/brand/nelsis-mark.svg", dark: "/brand/nelsis-mark-dark.svg" } */
  mark?: { light: string; dark?: string; alt?: string };
  /** Official full lockup as a light/dark image pair. Width/height give the aspect ratio. */
  image?: { light: string; dark?: string; width: number; height: number; alt?: string };
  variant?: "lockup" | "wordmark" | "mark";
  size?: "sm" | "md" | "lg";
  /** Product descriptor after the wordmark. */
  product?: string;
  className?: string;
}

const sizes = {
  sm: { mark: "h-5", word: "text-[15px]", product: "text-[10px]" },
  md: { mark: "h-7", word: "text-[18px]", product: "text-[11px]" },
  lg: { mark: "h-10", word: "text-[26px]", product: "text-[13px]" },
} as const;

export function Logo({ mark, image, variant = "lockup", size = "md", product = "Cloud", className }: LogoProps) {
  const s = sizes[size];
  if (image && variant === "lockup") {
    const h = { sm: 28, md: 40, lg: 64 }[size];
    const w = Math.round((h * image.width) / image.height);
    return (
      <span className={cn("inline-flex items-center", className)} role="img" aria-label={image.alt ?? `Nelsis ${product}`}>
        <img src={image.light} alt="" aria-hidden="true" width={w} height={h} className={cn("w-auto", image.dark && "dark:hidden")} style={{ height: h }} />
        {image.dark ? <img src={image.dark} alt="" aria-hidden="true" width={w} height={h} className="hidden w-auto dark:block" style={{ height: h }} /> : null}
      </span>
    );
  }
  const showMark = mark && variant !== "wordmark";
  const showWord = variant !== "mark" || !mark;
  return (
    <span className={cn("inline-flex items-center gap-2.5 text-ink", className)} aria-label={`Nelsis ${product}`} role="img">
      {showMark ? (
        <>
          <img src={mark.light} alt="" aria-hidden="true" className={cn(s.mark, "w-auto", mark.dark && "dark:hidden")} />
          {mark.dark ? <img src={mark.dark} alt="" aria-hidden="true" className={cn(s.mark, "hidden w-auto dark:block")} /> : null}
        </>
      ) : null}
      {showWord ? (
        <span aria-hidden="true" className="flex items-baseline gap-1.5 font-display leading-none">
          <span className={cn(s.word, "font-semibold tracking-[0.14em]")}>NELSIS</span>
          {product ? <span className={cn(s.product, "font-medium uppercase tracking-[0.28em] text-primary")}>{product}</span> : null}
        </span>
      ) : null}
    </span>
  );
}
