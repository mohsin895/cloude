"use client";
import * as React from "react";
import { cn } from "../lib/cn";
import { Skeleton } from "./Loading";

export interface Column<T> {
  key: string;
  header: React.ReactNode;
  cell: (row: T) => React.ReactNode;
  /** Return a comparable value to make the column sortable. */
  sortValue?: (row: T) => string | number;
  align?: "left" | "right" | "center";
  /** Hide below this breakpoint to keep tables readable on phones. */
  hideBelow?: "sm" | "md" | "lg";
  width?: string;
}

export interface DataTableProps<T> {
  columns: Column<T>[];
  rows: T[];
  rowKey: (row: T) => string;
  caption: string;
  /** Show the caption visually (it is always available to screen readers). */
  showCaption?: boolean;
  loading?: boolean;
  empty?: React.ReactNode;
  onRowClick?: (row: T) => void;
  dense?: boolean;
  className?: string;
}

const hide = { sm: "hidden sm:table-cell", md: "hidden md:table-cell", lg: "hidden lg:table-cell" } as const;
const alignCls = { left: "text-left", right: "text-right", center: "text-center" } as const;

export function DataTable<T>({ columns, rows, rowKey, caption, showCaption, loading, empty, onRowClick, dense, className }: DataTableProps<T>) {
  const [sort, setSort] = React.useState<{ key: string; dir: "asc" | "desc" } | null>(null);

  const sorted = React.useMemo(() => {
    if (!sort) return rows;
    const col = columns.find((c) => c.key === sort.key);
    if (!col?.sortValue) return rows;
    const get = col.sortValue;
    return [...rows].sort((a, b) => {
      const x = get(a), y = get(b);
      const r = x < y ? -1 : x > y ? 1 : 0;
      return sort.dir === "asc" ? r : -r;
    });
  }, [rows, sort, columns]);

  const cellPad = dense ? "px-4 py-2" : "px-4 py-3";

  return (
    <div className={cn("overflow-hidden rounded-lg border border-line bg-surface", className)}>
      <div className="overflow-x-auto">
        <table className="w-full border-collapse type-body-sm">
          <caption className={cn(showCaption ? "px-4 py-3 text-left type-heading-sm text-ink" : "sr-only")}>{caption}</caption>
          <thead className="sticky top-0 z-[var(--z-sticky)] bg-surface-sunken">
            <tr>
              {columns.map((c) => {
                const active = sort?.key === c.key;
                const ariaSort = active ? (sort!.dir === "asc" ? "ascending" : "descending") : c.sortValue ? "none" : undefined;
                return (
                  <th
                    key={c.key}
                    scope="col"
                    aria-sort={ariaSort}
                    style={c.width ? { width: c.width } : undefined}
                    className={cn("type-overline whitespace-nowrap border-b border-line text-ink-muted", cellPad, alignCls[c.align ?? "left"], c.hideBelow && hide[c.hideBelow])}
                  >
                    {c.sortValue ? (
                      <button
                        type="button"
                        onClick={() => setSort((s) => (s?.key === c.key ? { key: c.key, dir: s.dir === "asc" ? "desc" : "asc" } : { key: c.key, dir: "asc" }))}
                        className="inline-flex items-center gap-1 uppercase tracking-[inherit] hover:text-ink"
                      >
                        {c.header}
                        <svg viewBox="0 0 12 12" className={cn("size-3 transition-transform", active ? "text-ink" : "opacity-40", active && sort!.dir === "desc" && "rotate-180")} aria-hidden="true">
                          <path d="M3 7.5l3-3 3 3" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" />
                        </svg>
                      </button>
                    ) : (
                      c.header
                    )}
                  </th>
                );
              })}
            </tr>
          </thead>
          <tbody aria-busy={loading || undefined}>
            {loading
              ? Array.from({ length: 4 }, (_, i) => (
                  <tr key={i} className="border-b border-line last:border-0">
                    {columns.map((c) => (
                      <td key={c.key} className={cn(cellPad, c.hideBelow && hide[c.hideBelow])}>
                        <Skeleton shape="text" className="w-2/3" />
                      </td>
                    ))}
                  </tr>
                ))
              : sorted.length === 0
                ? (
                  <tr>
                    <td colSpan={columns.length} className="px-4 py-12 text-center text-ink-muted">{empty ?? "Nothing here yet."}</td>
                  </tr>
                )
                : sorted.map((row) => (
                    <tr
                      key={rowKey(row)}
                      onClick={onRowClick ? () => onRowClick(row) : undefined}
                      className={cn("border-b border-line last:border-0 transition-colors", onRowClick && "cursor-pointer hover:bg-primary-soft/50")}
                    >
                      {columns.map((c) => (
                        <td key={c.key} className={cn(cellPad, "text-ink", alignCls[c.align ?? "left"], c.hideBelow && hide[c.hideBelow])}>
                          {c.cell(row)}
                        </td>
                      ))}
                    </tr>
                  ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}
