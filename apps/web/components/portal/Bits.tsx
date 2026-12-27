import Link from "next/link";
import { Badge, Icon } from "@nelsis/ui";
import { statusOf } from "@/lib/portal/format";
import type { Pagination } from "@/lib/portal/types";

export function Status({ value, dot = true }: { value: string; dot?: boolean }) {
  const s = statusOf(value);
  return <Badge tone={s.tone} dot={dot}>{s.label}</Badge>;
}

/** Builds a link to the same page with some query parameters changed (null removes one). */
export function hrefWith(base: string, current: Record<string, string>, change: Record<string, string | number | null>): string {
  const p = new URLSearchParams(current);
  for (const [k, v] of Object.entries(change)) {
    if (v === null || v === "") p.delete(k);
    else p.set(k, String(v));
  }
  if (!("page" in change)) p.delete("page");
  const s = p.toString();
  return s ? `${base}?${s}` : base;
}

export function Pager({ base, current, pagination }: { base: string; current: Record<string, string>; pagination?: Pagination }) {
  if (!pagination || pagination.total === 0) return null;
  const { page, per_page, total, last_page } = pagination;
  const from = (page - 1) * per_page + 1;
  const to = Math.min(total, page * per_page);
  const link = "type-label inline-flex h-9 items-center rounded-md border border-line px-3 text-ink hover:bg-surface-sunken";
  return (
    <nav aria-label="Pagination" className="mt-4 flex flex-wrap items-center justify-between gap-3">
      <p className="type-body-sm text-ink-muted">Showing {from}–{to} of {total}</p>
      <div className="flex gap-2">
        {page > 1 ? <Link className={link} href={hrefWith(base, current, { page: page - 1 })} rel="prev">Previous</Link> : null}
        <span className="type-body-sm inline-flex h-9 items-center px-2 text-ink-muted">Page {page} of {last_page}</span>
        {page < last_page ? <Link className={link} href={hrefWith(base, current, { page: page + 1 })} rel="next">Next</Link> : null}
      </div>
    </nav>
  );
}

/** A sortable column header: plain link, so sorting is server-side and works without JavaScript. */
export function SortHeader({ label, field, base, current }: { label: string; field: string; base: string; current: Record<string, string> }) {
  const sort = current.sort ?? "";
  const active = sort === field || sort === `-${field}`;
  const desc = sort === `-${field}`;
  return (
    <Link href={hrefWith(base, current, { sort: active && !desc ? `-${field}` : field })} className="inline-flex items-center gap-1 hover:text-ink" aria-label={`Sort by ${label}`}>
      {label}
      <span aria-hidden="true" className={active ? "text-ink" : "opacity-40"}>{active ? (desc ? "↓" : "↑") : "↕"}</span>
    </Link>
  );
}

export function Table({ head, children, caption, empty }: { head: React.ReactNode[]; children: React.ReactNode; caption: string; empty?: React.ReactNode }) {
  const rows = Array.isArray(children) ? children.flat().filter(Boolean) : children ? [children] : [];
  return (
    <div className="overflow-hidden rounded-lg border border-line bg-surface">
      <div className="overflow-x-auto">
        <table className="type-body-sm w-full border-collapse">
          <caption className="sr-only">{caption}</caption>
          <thead className="bg-surface-sunken">
            <tr>{head.map((h, i) => <th key={i} scope="col" className="type-overline whitespace-nowrap border-b border-line px-4 py-3 text-left text-ink-muted">{h}</th>)}</tr>
          </thead>
          <tbody className="divide-y divide-line [&_td]:px-4 [&_td]:py-3 [&_td]:align-top [&_tr:hover]:bg-surface-sunken/50">{children}</tbody>
        </table>
      </div>
      {rows.length === 0 ? <div className="px-4 py-10 text-center">{empty ?? <p className="type-body-md text-ink-muted">Nothing to show.</p>}</div> : null}
    </div>
  );
}

type FilterOption = { value: string; label: string };
type Filter = { name: string; label: string; options: FilterOption[] };

/** Search + filters as a GET form (works without JavaScript) with an export link for the same filters. */
export function Toolbar({ base, current, search, filters = [], exportResource, hidden = {} }: {
  base: string; current: Record<string, string>; search?: string; filters?: Filter[]; exportResource?: string; hidden?: Record<string, string>;
}) {
  const exportQuery = new URLSearchParams({ resource: exportResource ?? "", ...current, ...hidden });
  exportQuery.delete("page");
  const control = "type-body-sm h-9 rounded-md border border-line bg-surface px-3 text-ink focus-visible:outline-2 focus-visible:outline-primary";
  return (
    <form method="get" action={base} role="search" className="mb-4 flex flex-wrap items-end gap-2">
      {Object.entries(hidden).map(([k, v]) => <input key={k} type="hidden" name={k} value={v} />)}
      {current.sort ? <input type="hidden" name="sort" value={current.sort} /> : null}
      {search ? (
        <label className="flex min-w-[200px] flex-1 flex-col gap-1">
          <span className="sr-only">Search</span>
          <input type="search" name="search" defaultValue={current.search ?? ""} placeholder={search} className={control} />
        </label>
      ) : null}
      {filters.map((f) => (
        <label key={f.name} className="flex flex-col gap-1">
          <span className="sr-only">{f.label}</span>
          <select name={f.name} defaultValue={current[f.name] ?? ""} className={control} aria-label={f.label}>
            <option value="">{f.label}: all</option>
            {f.options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </select>
        </label>
      ))}
      <button type="submit" className="type-label h-9 rounded-md bg-primary px-4 text-primary-ink hover:opacity-90">Apply</button>
      {Object.keys(current).some((k) => k !== "sort" && k !== "page") ? <Link href={base} className="type-label inline-flex h-9 items-center px-2 text-ink-muted hover:text-ink">Reset</Link> : null}
      {exportResource ? (
        <a href={`/account/export?${exportQuery}`} className="type-label ml-auto inline-flex h-9 items-center gap-2 rounded-md border border-line px-3 text-ink hover:bg-surface-sunken" download>
          <Icon name="document" className="size-4" /> Export CSV
        </a>
      ) : null}
    </form>
  );
}

export function KeyValues({ items }: { items: [string, React.ReactNode][] }) {
  return (
    <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
      {items.map(([k, v]) => (
        <div key={k} className="min-w-0">
          <dt className="type-body-sm text-ink-muted">{k}</dt>
          <dd className="type-body-md break-words text-ink">{v ?? "—"}</dd>
        </div>
      ))}
    </dl>
  );
}

export function Denied({ what }: { what: string }) {
  return (
    <div className="rounded-xl border border-line bg-surface p-8 text-center">
      <p className="type-heading-sm text-ink">You don’t have access to {what}</p>
      <p className="type-body-md mt-2 text-ink-muted">Your role in this organisation doesn’t include it. Ask an owner or administrator if you need access.</p>
    </div>
  );
}

export function Unavailable({ detail }: { detail: string }) {
  return (
    <div role="alert" className="rounded-xl border border-line bg-surface p-8 text-center">
      <p className="type-heading-sm text-ink">This page couldn’t load</p>
      <p className="type-body-md mt-2 text-ink-muted">{detail}</p>
    </div>
  );
}

export function Back({ href, label }: { href: string; label: string }) {
  return <p className="type-body-sm mb-2"><Link href={href} className="text-primary hover:underline">← {label}</Link></p>;
}
