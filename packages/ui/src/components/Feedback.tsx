"use client";
import * as React from "react";
import { cn } from "../lib/cn";

type Tone = "info" | "success" | "warning" | "danger";

const toneIcon: Record<Tone, React.ReactNode> = {
  info: <path d="M10 2a8 8 0 1 0 0 16 8 8 0 0 0 0-16Zm.9 12H9.1V9h1.8v5Zm0-6.5H9.1V5.8h1.8v1.7Z" fill="currentColor" />,
  success: <path d="M10 2a8 8 0 1 0 0 16 8 8 0 0 0 0-16Zm-1.2 11.2L5.6 10l1.3-1.3 1.9 1.9 4.3-4.3 1.3 1.3-5.6 5.6Z" fill="currentColor" />,
  warning: <path d="M10.9 2.6a1 1 0 0 0-1.8 0l-7 13A1 1 0 0 0 3 17h14a1 1 0 0 0 .9-1.4l-7-13ZM10.9 14H9.1v-1.8h1.8V14Zm0-3.5H9.1V6.5h1.8v4Z" fill="currentColor" />,
  danger: <path d="M10 2a8 8 0 1 0 0 16 8 8 0 0 0 0-16Zm3.5 10.3-1.2 1.2L10 11.2l-2.3 2.3-1.2-1.2L8.8 10 6.5 7.7l1.2-1.2L10 8.8l2.3-2.3 1.2 1.2L11.2 10l2.3 2.3Z" fill="currentColor" />,
};

const toneCls: Record<Tone, string> = {
  info: "bg-info-soft text-info",
  success: "bg-success-soft text-success",
  warning: "bg-warning-soft text-warning",
  danger: "bg-danger-soft text-danger",
};

export interface AlertProps {
  tone?: Tone;
  title: React.ReactNode;
  children?: React.ReactNode;
  action?: React.ReactNode;
  onDismiss?: () => void;
  className?: string;
}

/** Inline, persistent message tied to a page or section (overdue invoice, provisioning failed). */
export function Alert({ tone = "info", title, children, action, onDismiss, className }: AlertProps) {
  return (
    <div role={tone === "danger" || tone === "warning" ? "alert" : "status"} className={cn("flex gap-3 rounded-lg border border-current/15 p-4", toneCls[tone], className)}>
      <svg viewBox="0 0 20 20" className="mt-0.5 size-5 shrink-0" aria-hidden="true">{toneIcon[tone]}</svg>
      <div className="flex min-w-0 flex-1 flex-col gap-1">
        <p className="type-heading-sm">{title}</p>
        {children ? <div className="type-body-sm text-ink">{children}</div> : null}
        {action ? <div className="mt-2 flex gap-2">{action}</div> : null}
      </div>
      {onDismiss ? (
        <button type="button" aria-label="Dismiss" onClick={onDismiss} className="-m-1 inline-flex size-7 items-center justify-center rounded-sm opacity-70 hover:opacity-100">
          <svg viewBox="0 0 20 20" className="size-4" aria-hidden="true"><path d="M5 5l10 10M15 5L5 15" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" /></svg>
        </button>
      ) : null}
    </div>
  );
}

/* ---------- Toasts ---------- */

export interface ToastOptions {
  tone?: Tone;
  title: string;
  description?: string;
  /** ms; 0 keeps it until dismissed. Errors default to 0 so they are never missed. */
  duration?: number;
  action?: { label: string; onClick: () => void };
}
interface ToastItem extends ToastOptions { id: number }

const ToastContext = React.createContext<{ toast: (t: ToastOptions) => number; dismiss: (id: number) => void } | null>(null);

export function useToast() {
  const ctx = React.useContext(ToastContext);
  if (!ctx) throw new Error("useToast must be used inside <ToastProvider>");
  return ctx;
}

export function ToastProvider({ children, max = 4 }: { children: React.ReactNode; max?: number }) {
  const [items, setItems] = React.useState<ToastItem[]>([]);
  const seq = React.useRef(0);
  const dismiss = React.useCallback((id: number) => setItems((xs) => xs.filter((x) => x.id !== id)), []);
  const toast = React.useCallback(
    (t: ToastOptions) => {
      const id = ++seq.current;
      setItems((xs) => [...xs, { ...t, id }].slice(-max));
      const duration = t.duration ?? (t.tone === "danger" ? 0 : 5000);
      if (duration > 0) window.setTimeout(() => dismiss(id), duration);
      return id;
    },
    [dismiss, max]
  );
  return (
    <ToastContext.Provider value={{ toast, dismiss }}>
      {children}
      <div aria-live="polite" aria-relevant="additions" className="pointer-events-none fixed inset-x-0 bottom-0 z-[var(--z-toast)] flex flex-col items-center gap-2 p-4 sm:items-end">
        {items.map((t) => (
          <Toast key={t.id} item={t} onDismiss={() => dismiss(t.id)} />
        ))}
      </div>
    </ToastContext.Provider>
  );
}

function Toast({ item, onDismiss }: { item: ToastItem; onDismiss: () => void }) {
  const tone = item.tone ?? "info";
  return (
    <div role={tone === "danger" ? "alert" : "status"} className="nc-toast-enter pointer-events-auto flex w-full max-w-[380px] gap-3 rounded-lg border border-line bg-surface-raised p-4 elevation-lg">
      <svg viewBox="0 0 20 20" className={cn("mt-0.5 size-5 shrink-0", toneCls[tone].split(" ")[1])} aria-hidden="true">{toneIcon[tone]}</svg>
      <div className="flex min-w-0 flex-1 flex-col gap-0.5">
        <p className="type-label text-ink">{item.title}</p>
        {item.description ? <p className="type-body-sm text-ink-muted">{item.description}</p> : null}
        {item.action ? (
          <button type="button" className="type-label mt-1 self-start text-primary hover:underline underline-offset-4" onClick={() => { item.action!.onClick(); onDismiss(); }}>
            {item.action.label}
          </button>
        ) : null}
      </div>
      <button type="button" aria-label="Dismiss notification" onClick={onDismiss} className="-m-1 inline-flex size-7 shrink-0 items-center justify-center rounded-sm text-ink-subtle hover:text-ink">
        <svg viewBox="0 0 20 20" className="size-4" aria-hidden="true"><path d="M5 5l10 10M15 5L5 15" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" /></svg>
      </button>
    </div>
  );
}

/* ---------- Tooltip (hover + keyboard focus; text only) ---------- */

export function Tooltip({ content, children, side = "top" }: { content: string; children: React.ReactElement<{ "aria-describedby"?: string }>; side?: "top" | "bottom" }) {
  const id = React.useId().replace(/:/g, "");
  return (
    <span className="group/tt relative inline-flex">
      {React.cloneElement(children, { "aria-describedby": id })}
      <span
        role="tooltip"
        id={id}
        className={cn(
          "pointer-events-none absolute left-1/2 z-[var(--z-dropdown)] -translate-x-1/2 whitespace-nowrap rounded-sm bg-ink px-2 py-1 text-[12px] leading-4 text-ink-inverse opacity-0 elevation-md transition-opacity duration-[var(--duration-fast)]",
          "group-hover/tt:opacity-100 group-focus-within/tt:opacity-100",
          side === "top" ? "bottom-full mb-2" : "top-full mt-2"
        )}
      >
        {content}
      </span>
    </span>
  );
}
