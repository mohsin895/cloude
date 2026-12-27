"use client";
import * as React from "react";
import { cn } from "../lib/cn";

/* Modal and Drawer use the native <dialog> element with showModal():
   focus is trapped, the page behind becomes inert, Esc closes, and the dialog renders in the top layer.
   Focus returns to the element that opened it. */

function useDialog(open: boolean, onOpenChange: (o: boolean) => void) {
  const ref = React.useRef<HTMLDialogElement>(null);
  const opener = React.useRef<HTMLElement | null>(null);
  React.useEffect(() => {
    const d = ref.current;
    if (!d) return;
    if (open && !d.open) {
      opener.current = document.activeElement as HTMLElement | null;
      d.showModal();
      // Move focus in explicitly: [autofocus] first, else the first focusable control, else the dialog.
      const target = d.querySelector<HTMLElement>("[autofocus]") ??
        d.querySelector<HTMLElement>('button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])');
      if (target) target.focus();
      else { d.tabIndex = -1; d.focus(); }
    } else if (!open && d.open) {
      d.close();
      opener.current?.focus?.();
    }
  }, [open]);
  React.useEffect(() => {
    const d = ref.current;
    if (!d) return;
    const onCancel = (e: Event) => { e.preventDefault(); onOpenChange(false); };
    d.addEventListener("cancel", onCancel);
    return () => d.removeEventListener("cancel", onCancel);
  }, [onOpenChange]);
  const onBackdrop = (e: React.MouseEvent<HTMLDialogElement>) => {
    if (e.target === e.currentTarget) onOpenChange(false);
  };
  return { ref, onBackdrop };
}

const closeIcon = (
  <svg viewBox="0 0 20 20" className="size-[18px]" aria-hidden="true"><path d="M5 5l10 10M15 5L5 15" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" /></svg>
);

export interface ModalProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  title: React.ReactNode;
  description?: React.ReactNode;
  children?: React.ReactNode;
  footer?: React.ReactNode;
  size?: "sm" | "md" | "lg";
  /** Destructive confirmations: clicking the backdrop does not close. */
  dismissible?: boolean;
  className?: string;
}

const modalWidth = { sm: "max-w-[400px]", md: "max-w-[560px]", lg: "max-w-[760px]" } as const;

export function Modal({ open, onOpenChange, title, description, children, footer, size = "md", dismissible = true, className }: ModalProps) {
  const { ref, onBackdrop } = useDialog(open, onOpenChange);
  const id = React.useId().replace(/:/g, "");
  return (
    <dialog
      ref={ref}
      aria-labelledby={`${id}-t`}
      aria-describedby={description ? `${id}-d` : undefined}
      onClick={dismissible ? onBackdrop : undefined}
      className={cn(
        "nc-dialog m-auto w-[calc(100%-2rem)] rounded-xl border border-line bg-surface-raised p-0 text-ink elevation-lg",
        "max-h-[calc(100dvh-2rem)] overflow-hidden",
        modalWidth[size],
        className
      )}
    >
      {open ? (
        <div className="flex max-h-[calc(100dvh-2rem)] flex-col">
          <div className="flex items-start justify-between gap-4 px-6 pt-6">
            <div className="flex flex-col gap-1">
              <h2 id={`${id}-t`} className="type-heading-md">{title}</h2>
              {description ? <p id={`${id}-d`} className="type-body-sm text-ink-muted">{description}</p> : null}
            </div>
            <button type="button" onClick={() => onOpenChange(false)} aria-label="Close" className="-mr-2 -mt-1 inline-flex size-8 items-center justify-center rounded-sm text-ink-muted hover:bg-surface-sunken hover:text-ink">
              {closeIcon}
            </button>
          </div>
          {children ? <div className="overflow-y-auto px-6 py-5">{children}</div> : <div className="h-5" />}
          {footer ? <div className="flex flex-col-reverse gap-2 border-t border-line bg-surface-sunken/60 px-6 py-4 sm:flex-row sm:justify-end">{footer}</div> : null}
        </div>
      ) : null}
    </dialog>
  );
}

export interface DrawerProps extends Omit<ModalProps, "size" | "dismissible"> {
  side?: "right" | "left";
  width?: "sm" | "md" | "lg";
}

const drawerWidth = { sm: "max-w-[360px]", md: "max-w-[480px]", lg: "max-w-[640px]" } as const;

export function Drawer({ open, onOpenChange, title, description, children, footer, side = "right", width = "md", className }: DrawerProps) {
  const { ref, onBackdrop } = useDialog(open, onOpenChange);
  const id = React.useId().replace(/:/g, "");
  return (
    <dialog
      ref={ref}
      data-side={side}
      aria-labelledby={`${id}-t`}
      aria-describedby={description ? `${id}-d` : undefined}
      onClick={onBackdrop}
      className={cn(
        "nc-drawer fixed inset-y-0 m-0 h-dvh max-h-none w-full border-line bg-surface-raised p-0 text-ink elevation-lg",
        side === "right" ? "right-0 left-auto border-l" : "left-0 right-auto border-r",
        drawerWidth[width],
        className
      )}
    >
      {open ? (
        <div className="flex h-full flex-col">
          <div className="flex items-start justify-between gap-4 border-b border-line px-6 py-5">
            <div className="flex flex-col gap-1">
              <h2 id={`${id}-t`} className="type-heading-md">{title}</h2>
              {description ? <p id={`${id}-d`} className="type-body-sm text-ink-muted">{description}</p> : null}
            </div>
            <button type="button" onClick={() => onOpenChange(false)} aria-label="Close" className="-mr-2 inline-flex size-8 items-center justify-center rounded-sm text-ink-muted hover:bg-surface-sunken hover:text-ink">
              {closeIcon}
            </button>
          </div>
          <div className="flex-1 overflow-y-auto px-6 py-5">{children}</div>
          {footer ? <div className="flex gap-2 border-t border-line px-6 py-4 justify-end">{footer}</div> : null}
        </div>
      ) : null}
    </dialog>
  );
}
