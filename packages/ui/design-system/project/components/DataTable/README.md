# DataTable

A typed table for invoices, services, domains and admin lists: sortable columns, responsive column hiding, sticky header, loading and empty states.

- Always pass a `caption` (shown or screen-reader only). Sortable headers set `aria-sort`.
- Right-align numbers and money; format money with `formatMoney` (lakh grouping for BDT). Use `type-mono-sm` for IDs.
- Hide low-priority columns with `hideBelow` rather than horizontal scrolling where possible.
- `loading` renders skeleton rows; `empty` should say what will appear and how to get it.
- Pair with `Pagination` for server-side paging; the table itself does not page.
