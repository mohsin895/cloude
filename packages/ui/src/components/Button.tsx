"use client";
import * as React from "react";
import { type VariantProps } from "class-variance-authority";
import { buttonVariants } from "./button-variants";

export { buttonVariants };
import { cn } from "../lib/cn";
import { Spinner } from "./Loading";

export interface ButtonProps
  extends React.ButtonHTMLAttributes<HTMLButtonElement>,
    VariantProps<typeof buttonVariants> {
  /** Shows a spinner, sets aria-busy and blocks clicks. Label stays for layout stability. */
  loading?: boolean;
  leadingIcon?: React.ReactNode;
  trailingIcon?: React.ReactNode;
}

export const Button = React.forwardRef<HTMLButtonElement, ButtonProps>(function Button(
  { className, variant, size, fullWidth, loading = false, leadingIcon, trailingIcon, children, disabled, type = "button", ...props },
  ref
) {
  return (
    <button
      ref={ref}
      type={type}
      className={cn(buttonVariants({ variant, size, fullWidth }), className)}
      disabled={disabled || loading}
      aria-busy={loading || undefined}
      {...props}
    >
      {loading ? (
        <span className="absolute inset-0 grid place-items-center" aria-hidden="true">
          <Spinner size="sm" />
        </span>
      ) : null}
      <span className={cn("inline-flex items-center gap-2", loading && "invisible")}>
        {leadingIcon ? <span className="inline-flex shrink-0 [&>svg]:size-4" aria-hidden="true">{leadingIcon}</span> : null}
        {children}
        {trailingIcon ? <span className="inline-flex shrink-0 [&>svg]:size-4" aria-hidden="true">{trailingIcon}</span> : null}
      </span>
    </button>
  );
});

export interface IconButtonProps extends Omit<ButtonProps, "leadingIcon" | "trailingIcon" | "children"> {
  /** Required: icon-only buttons need an accessible name. */
  label: string;
  icon: React.ReactNode;
}

export const IconButton = React.forwardRef<HTMLButtonElement, IconButtonProps>(function IconButton(
  { label, icon, size = "icon", variant = "ghost", className, ...props },
  ref
) {
  return (
    <Button ref={ref} aria-label={label} title={label} size={size} variant={variant} className={cn("[&_svg]:size-[18px]", className)} {...props}>
      {icon}
    </Button>
  );
});
