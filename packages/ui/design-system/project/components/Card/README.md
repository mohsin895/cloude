# Card

The container for a unit of content: a plan, a service, a form section. Variants: `default`, `featured`, `glass`, `sunken`, `outline`.

- `featured` (glow + primary border) appears once per view: the recommended plan.
- `glass` is for content floating over the hero, gridlines or 3D scene; on flat backgrounds use `default`. Glass falls back to a solid surface when blur is unavailable or transparency is reduced.
- `interactive` adds hover lift for whole-card links; put one real link inside and stretch it, never nest buttons in a clickable card.
- Compose with `CardHeader`, `CardBody`, `CardFooter`; padding is `md` (20/24px).
