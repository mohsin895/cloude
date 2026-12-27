"use client";
import * as React from "react";
import { cn } from "../lib/cn";

export type ThemePreference = "light" | "dark" | "system";
const STORAGE_KEY = "nc-theme";

/** Inline this in <head> (before paint) to avoid a flash of the wrong theme. */
export const themeInitScript = `(function(){try{var p=localStorage.getItem("${STORAGE_KEY}")||"system";var d=p==="dark"||(p==="system"&&matchMedia("(prefers-color-scheme: dark)").matches);document.documentElement.dataset.theme=d?"dark":"light";}catch(e){document.documentElement.dataset.theme="light";}})();`;

const ThemeContext = React.createContext<{ preference: ThemePreference; resolved: "light" | "dark"; setPreference: (p: ThemePreference) => void } | null>(null);

export function ThemeProvider({ children, defaultPreference = "system" }: { children: React.ReactNode; defaultPreference?: ThemePreference }) {
  const [preference, setPref] = React.useState<ThemePreference>(defaultPreference);
  const [systemDark, setSystemDark] = React.useState(false);

  React.useEffect(() => {
    try {
      const saved = localStorage.getItem(STORAGE_KEY) as ThemePreference | null;
      if (saved) setPref(saved);
    } catch { /* storage unavailable: keep default */ }
    const mq = matchMedia("(prefers-color-scheme: dark)");
    setSystemDark(mq.matches);
    const on = (e: MediaQueryListEvent) => setSystemDark(e.matches);
    mq.addEventListener("change", on);
    return () => mq.removeEventListener("change", on);
  }, []);

  const resolved = preference === "system" ? (systemDark ? "dark" : "light") : preference;

  React.useEffect(() => {
    document.documentElement.dataset.theme = resolved;
  }, [resolved]);

  const setPreference = React.useCallback((p: ThemePreference) => {
    setPref(p);
    try { localStorage.setItem(STORAGE_KEY, p); } catch { /* ignore */ }
  }, []);

  return <ThemeContext.Provider value={{ preference, resolved, setPreference }}>{children}</ThemeContext.Provider>;
}

export function useTheme() {
  const ctx = React.useContext(ThemeContext);
  if (!ctx) throw new Error("useTheme must be used inside <ThemeProvider>");
  return ctx;
}

const options: { id: ThemePreference; label: string; icon: React.ReactNode }[] = [
  { id: "light", label: "Light", icon: <path d="M10 6.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7ZM10 2v2M10 16v2M2 10h2M16 10h2M4.3 4.3l1.4 1.4M14.3 14.3l1.4 1.4M4.3 15.7l1.4-1.4M14.3 5.7l1.4-1.4" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" fill="none" /> },
  { id: "system", label: "System", icon: <path d="M3 4.5h14v9H3zM7 16.5h6M10 13.5v3" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" fill="none" /> },
  { id: "dark", label: "Dark", icon: <path d="M16 12.5A6.5 6.5 0 0 1 7.5 4a6.5 6.5 0 1 0 8.5 8.5Z" stroke="currentColor" strokeWidth="1.5" strokeLinejoin="round" fill="none" /> },
];

/** Segmented light / system / dark control. */
export function ThemeToggle({ className }: { className?: string }) {
  const { preference, setPreference } = useTheme();
  return (
    <div role="radiogroup" aria-label="Colour theme" className={cn("inline-flex rounded-full border border-line bg-surface-sunken p-0.5", className)}>
      {options.map((o) => (
        <button
          key={o.id}
          type="button"
          role="radio"
          aria-checked={preference === o.id}
          aria-label={o.label}
          title={o.label}
          onClick={() => setPreference(o.id)}
          className={cn(
            "inline-flex size-7 items-center justify-center rounded-full transition-colors duration-[var(--duration-fast)]",
            preference === o.id ? "bg-surface text-ink elevation-xs" : "text-ink-subtle hover:text-ink"
          )}
        >
          <svg viewBox="0 0 20 20" className="size-4" aria-hidden="true">{o.icon}</svg>
        </button>
      ))}
    </div>
  );
}
