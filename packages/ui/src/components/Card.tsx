import * as React from "react";
import { cva, type VariantProps } from "class-variance-authority";
import { cn } from "../lib/cn";

export const cardVariants = cva("relative flex flex-col rounded-lg text-ink", {
  variants: {
    variant: {
      default: "bg-surface border border-line elevation-sm",
      glass: "nc-glass rounded-xl elevation-md",
      featured: "bg-surface border border-primary elevation-glow",
      sunken: "bg-surface-sunken border border-line",
      outline: "border border-line",
    },
    interactive: {
      true: "transition-[box-shadow,transform,border-color] duration-[var(--duration-base)] ease-standard hover:-translate-y-0.5 hover:elevation-md motion-reduce:hover:translate-y-0 focus-within:elevation-md",
    },
    padding: { none: "", sm: "p-4", md: "p-5 md:p-6", lg: "p-6 md:p-8" },
  },
  defaultVariants: { variant: "default", padding: "md" },
});

export interface CardProps extends React.HTMLAttributes<HTMLDivElement>, VariantProps<typeof cardVariants> {
  as?: "div" | "section" | "article" | "li";
}

export function Card({ as = "div", variant, interactive, padding, className, ...props }: CardProps) {
  const Tag = as as "div";
  return <Tag className={cn(cardVariants({ variant, interactive, padding }), className)} {...props} />;
}

export function CardHeader({ className, title, description, action, eyebrow }: { className?: string; title: React.ReactNode; description?: React.ReactNode; action?: React.ReactNode; eyebrow?: React.ReactNode }) {
  return (
    <div className={cn("flex items-start justify-between gap-4", className)}>
      <div className="flex min-w-0 flex-col gap-1">
        {eyebrow ? <span className="type-overline text-ink-subtle">{eyebrow}</span> : null}
        <h3 className="type-heading-md text-ink">{title}</h3>
        {description ? <p className="type-body-sm text-ink-muted">{description}</p> : null}
      </div>
      {action ? <div className="shrink-0">{action}</div> : null}
    </div>
  );
}

export function CardBody({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return <div className={cn("mt-5 flex flex-col gap-4", className)} {...props} />;
}

export function CardFooter({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) {
  return <div className={cn("mt-6 flex items-center justify-end gap-3 border-t border-line pt-4", className)} {...props} />;
}
