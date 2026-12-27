"use client";
import * as React from "react";
import Link from "next/link";

/* Pick up to four search results to compare side by side. Selection lives in this page only. */
const Ctx = React.createContext<{ ids: string[]; toggle: (id: string) => void }>({ ids: [], toggle: () => {} });

export function CompareTray({ currency, children }: { currency: string; children: React.ReactNode }) {
  const [ids, setIds] = React.useState<string[]>([]);
  const toggle = React.useCallback((id: string) => setIds((x) => (x.includes(id) ? x.filter((y) => y !== id) : x.length >= 4 ? x : [...x, id])), []);
  return (
    <Ctx.Provider value={{ ids, toggle }}>
      {children}
      {ids.length ? (
        <div className="fixed inset-x-0 bottom-0 z-[var(--z-sticky)] border-t border-line bg-surface/95 px-4 py-3 backdrop-blur">
          <div className="mx-auto flex max-w-[1200px] items-center justify-between gap-3 pr-36 sm:pr-44">
            <p className="type-body-sm text-ink">{ids.length} selected{ids.length < 2 ? " — choose at least 2" : ids.length === 4 ? " (maximum)" : ""}</p>
            <div className="flex gap-2">
              <button type="button" onClick={() => setIds([])} className="type-label h-9 rounded-md px-3 text-ink-muted hover:text-ink">Clear</button>
              {ids.length >= 2 ? <Link href={`/compare/plans?plans=${ids.join(",")}&currency=${currency}`} className="type-label inline-flex h-9 items-center rounded-md bg-primary px-4 text-primary-ink">Compare {ids.length} plans</Link> : null}
            </div>
          </div>
        </div>
      ) : null}
    </Ctx.Provider>
  );
}

export function CompareToggle({ id, name }: { id: string; name: string }) {
  const { ids, toggle } = React.useContext(Ctx);
  const on = ids.includes(id);
  return (
    <label className="type-body-sm inline-flex cursor-pointer items-center gap-1.5 text-ink-muted">
      <input type="checkbox" checked={on} onChange={() => toggle(id)} disabled={!on && ids.length >= 4} aria-label={`Compare ${name}`} className="size-4 accent-[var(--primary)]" />
      Compare
    </label>
  );
}
