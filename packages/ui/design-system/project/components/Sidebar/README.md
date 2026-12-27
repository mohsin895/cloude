# Sidebar

Primary navigation for the customer portal and admin: grouped links with icons, counts, a header and a footer slot.

- Visible from `lg` (1024px); below that, render the same `sections` inside a `Drawer` opened from the top bar.
- Group by task (Services, Account); at most 7 items per group. The active item sets `aria-current="page"`.
- Pass `renderLink` to use the Next.js `Link` component.
