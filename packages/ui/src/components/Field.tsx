"use client";
import * as React from "react";
import { cn } from "../lib/cn";

/* ---------- Field: label + control + hint/error, wired for screen readers ---------- */

interface FieldContextValue {
  id: string;
  hintId?: string;
  errorId?: string;
  invalid: boolean;
  required: boolean;
}
const FieldContext = React.createContext<FieldContextValue | null>(null);

/** Controls inside a Field pick up id, aria-describedby, aria-invalid and required automatically. */
type ControlA11y = { id?: string; "aria-describedby"?: string; "aria-invalid"?: React.AriaAttributes["aria-invalid"]; required?: boolean };
export function useFieldControl<P extends ControlA11y>(props: P): ControlA11y {
  const ctx = React.useContext(FieldContext);
  if (!ctx) return { id: props.id, "aria-describedby": props["aria-describedby"], "aria-invalid": props["aria-invalid"], required: props.required };
  const describedBy = [props["aria-describedby"], ctx.hintId, ctx.errorId].filter(Boolean).join(" ") || undefined;
  return {
    id: props.id ?? ctx.id,
    "aria-describedby": describedBy,
    "aria-invalid": ctx.invalid || props["aria-invalid"] || undefined,
    required: props.required ?? ctx.required,
  };
}

export interface FieldProps {
  label: React.ReactNode;
  hint?: React.ReactNode;
  error?: React.ReactNode;
  required?: boolean;
  /** Visually hide the label (it stays available to screen readers). */
  hideLabel?: boolean;
  className?: string;
  children: React.ReactNode;
  id?: string;
}

export function Field({ label, hint, error, required = false, hideLabel, className, children, id: idProp }: FieldProps) {
  const auto = React.useId();
  const id = idProp ?? `f${auto.replace(/:/g, "")}`;
  const hintId = hint ? `${id}-hint` : undefined;
  const errorId = error ? `${id}-error` : undefined;
  return (
    <FieldContext.Provider value={{ id, hintId, errorId, invalid: Boolean(error), required }}>
      <div className={cn("flex flex-col gap-1.5", className)}>
        <label htmlFor={id} className={cn("type-label text-ink", hideLabel && "sr-only")}>
          {label}
          {required ? <span className="text-danger" aria-hidden="true"> *</span> : null}
        </label>
        {children}
        {error ? (
          <p id={errorId} className="type-body-sm text-danger flex items-start gap-1.5">
            <svg viewBox="0 0 16 16" className="mt-0.5 size-3.5 shrink-0" aria-hidden="true"><path fill="currentColor" d="M8 1a7 7 0 1 0 0 14A7 7 0 0 0 8 1Zm.75 10.5h-1.5V10h1.5v1.5Zm0-3h-1.5v-4h1.5v4Z" /></svg>
            {error}
          </p>
        ) : hint ? (
          <p id={hintId} className="type-body-sm text-ink-muted">{hint}</p>
        ) : null}
      </div>
    </FieldContext.Provider>
  );
}

/* ---------- Input ---------- */

const controlBase = [
  "w-full bg-surface text-ink placeholder:text-ink-subtle",
  "border border-line-strong rounded-md elevation-xs",
  "transition-[border-color,box-shadow] duration-[var(--duration-fast)] ease-standard",
  "hover:border-ink-subtle",
  "focus:outline-none focus:border-ring focus:shadow-[0_0_0_3px_color-mix(in_oklab,var(--ring)_25%,transparent)]",
  "aria-[invalid=true]:border-danger aria-[invalid=true]:focus:shadow-[0_0_0_3px_color-mix(in_oklab,var(--danger)_25%,transparent)]",
  "disabled:cursor-not-allowed disabled:bg-surface-sunken disabled:text-ink-subtle",
].join(" ");

const inputSize = { sm: "h-8 px-2.5 type-body-sm", md: "h-10 px-3 type-body-md", lg: "h-12 px-4 type-body-md" } as const;

export interface InputProps extends Omit<React.InputHTMLAttributes<HTMLInputElement>, "size"> {
  size?: keyof typeof inputSize;
  leading?: React.ReactNode;
  trailing?: React.ReactNode;
  /** Monospace text: IPs, hostnames, API keys, auth codes. */
  mono?: boolean;
  /** Classes for the wrapper rendered when leading/trailing content is present (e.g. flex-1). */
  wrapperClassName?: string;
}

export const Input = React.forwardRef<HTMLInputElement, InputProps>(function Input(
  { size = "md", leading, trailing, mono, className, wrapperClassName, ...props },
  ref
) {
  const a11y = useFieldControl(props);
  const input = (
    <input
      ref={ref}
      {...props}
      {...a11y}
      className={cn(controlBase, inputSize[size], mono && "font-mono", leading && "pl-9", trailing && "pr-10", className)}
    />
  );
  if (!leading && !trailing) return input;
  return (
    <div className={cn("relative", wrapperClassName)}>
      {leading ? <span className="pointer-events-none absolute inset-y-0 left-3 flex items-center text-ink-subtle [&>svg]:size-4" aria-hidden="true">{leading}</span> : null}
      {input}
      {trailing ? <span className="absolute inset-y-0 right-2 flex items-center text-ink-subtle [&>svg]:size-4">{trailing}</span> : null}
    </div>
  );
});

export const Textarea = React.forwardRef<HTMLTextAreaElement, React.TextareaHTMLAttributes<HTMLTextAreaElement>>(function Textarea(
  { className, rows = 4, ...props },
  ref
) {
  const a11y = useFieldControl(props);
  return <textarea ref={ref} rows={rows} {...props} {...a11y} className={cn(controlBase, "px-3 py-2.5 type-body-md resize-y", className)} />;
});

export interface SelectProps extends Omit<React.SelectHTMLAttributes<HTMLSelectElement>, "size"> {
  size?: keyof typeof inputSize;
}

/** Native select: best mobile UX and accessibility. Use for ≤ ~15 options; use a combobox for searchable lists. */
export const Select = React.forwardRef<HTMLSelectElement, SelectProps>(function Select({ size = "md", className, children, ...props }, ref) {
  const a11y = useFieldControl(props);
  return (
    <div className="relative">
      <select ref={ref} {...props} {...a11y} className={cn(controlBase, inputSize[size], "appearance-none pr-9 cursor-pointer", className)}>
        {children}
      </select>
      <svg viewBox="0 0 16 16" className="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-ink-muted" aria-hidden="true">
        <path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
      </svg>
    </div>
  );
});

/* ---------- Checkbox & Switch ---------- */

export interface CheckboxProps extends Omit<React.InputHTMLAttributes<HTMLInputElement>, "type"> {
  label: React.ReactNode;
  description?: React.ReactNode;
}

export const Checkbox = React.forwardRef<HTMLInputElement, CheckboxProps>(function Checkbox({ label, description, className, id: idProp, ...props }, ref) {
  const auto = React.useId();
  const id = idProp ?? `c${auto.replace(/:/g, "")}`;
  return (
    <div className={cn("flex items-start gap-3", className)}>
      <span className="relative mt-0.5 inline-flex size-[18px] shrink-0">
        <input
          ref={ref}
          id={id}
          type="checkbox"
          aria-describedby={description ? `${id}-d` : undefined}
          className="peer size-[18px] cursor-pointer appearance-none rounded-xs border border-line-strong bg-surface transition-colors checked:border-primary checked:bg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring disabled:opacity-50"
          {...props}
        />
        <svg viewBox="0 0 16 16" className="pointer-events-none absolute inset-0 m-auto size-3.5 text-primary-ink opacity-0 peer-checked:opacity-100" aria-hidden="true">
          <path d="M3.5 8.5l3 3 6-7" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      </span>
      <span className="flex flex-col">
        <label htmlFor={id} className="type-body-md text-ink cursor-pointer">{label}</label>
        {description ? <span id={`${id}-d`} className="type-body-sm text-ink-muted">{description}</span> : null}
      </span>
    </div>
  );
});

export interface SwitchProps extends Omit<React.ButtonHTMLAttributes<HTMLButtonElement>, "onChange"> {
  checked: boolean;
  onCheckedChange: (checked: boolean) => void;
  label: React.ReactNode;
  description?: React.ReactNode;
}

/** For settings that apply immediately (auto-renew, MFA). Use a Checkbox inside forms that need a submit. */
export function Switch({ checked, onCheckedChange, label, description, disabled, className, id: idProp, ...props }: SwitchProps) {
  const auto = React.useId();
  const id = idProp ?? `s${auto.replace(/:/g, "")}`;
  return (
    <div className={cn("flex items-start justify-between gap-4", className)}>
      <span className="flex flex-col">
        <label htmlFor={id} className="type-body-md text-ink cursor-pointer">{label}</label>
        {description ? <span id={`${id}-d`} className="type-body-sm text-ink-muted">{description}</span> : null}
      </span>
      <button
        id={id}
        type="button"
        role="switch"
        aria-checked={checked}
        aria-describedby={description ? `${id}-d` : undefined}
        disabled={disabled}
        onClick={() => onCheckedChange(!checked)}
        className={cn(
          "relative inline-flex h-6 w-11 shrink-0 cursor-pointer items-center rounded-full border transition-colors duration-[var(--duration-fast)]",
          checked ? "bg-primary border-primary" : "bg-surface-sunken border-line-strong",
          "focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring disabled:cursor-not-allowed disabled:opacity-50"
        )}
        {...props}
      >
        <span
          aria-hidden="true"
          className={cn(
            "inline-block size-[18px] rounded-full elevation-sm transition-transform duration-[var(--duration-base)] ease-emphasized",
            checked ? "translate-x-[22px] bg-primary-ink" : "translate-x-[2px] bg-ink-subtle"
          )}
        />
      </button>
    </div>
  );
}
