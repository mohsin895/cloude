// Server-safe class recipe for buttons (no "use client"): usable on <a>/<Link> in server components.
import { cva } from "class-variance-authority";

export const buttonVariants = cva(
  [
    "relative inline-flex items-center justify-center gap-2 whitespace-nowrap select-none",
    "type-label rounded-md border border-transparent",
    "transition-[background-color,border-color,color,box-shadow,transform] duration-[var(--duration-fast)] ease-standard",
    "hover:-translate-y-px active:translate-y-px disabled:pointer-events-none disabled:opacity-50",
    "focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring",
  ],
  {
    variants: {
      variant: {
        primary: "nc-btn-primary overflow-hidden bg-primary text-primary-ink hover:bg-primary-hover elevation-xs",
        secondary: "bg-surface text-ink border-line-strong hover:bg-surface-sunken",
        soft: "bg-primary-soft text-primary-soft-ink hover:brightness-95 dark:hover:brightness-125",
        ghost: "bg-transparent text-ink-muted hover:bg-surface-sunken hover:text-ink",
        glass: "nc-glass text-ink hover:bg-surface-raised hover:border-primary",
        danger: "bg-danger text-danger-ink hover:brightness-110",
        link: "h-auto px-0 bg-transparent text-primary underline-offset-4 hover:underline",
      },
      size: {
        sm: "h-8 px-3 rounded-sm",
        md: "h-10 px-4",
        lg: "h-12 px-6 text-[15px]",
        icon: "h-10 w-10 p-0",
        "icon-sm": "h-8 w-8 p-0 rounded-sm",
      },
      fullWidth: { true: "w-full" },
    },
    defaultVariants: { variant: "primary", size: "md" },
  }
);
