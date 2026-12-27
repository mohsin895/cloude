# Icon

Renders an icon from the NELSIS registry by name: Lucide on a 24px grid with 1.75 stroke, plus four NELSIS glyphs drawn to the same grid (`gpu`, `vds`, `dedicated`, `cloud`).

- Use registry names (`hosting`, `vps`, `billing`), never import icons ad hoc, so product icons stay consistent and can be swapped in one place.
- Sizes: `xs` 14, `sm` 16, `md` 18 (default in UI), `lg` 20, `xl` 24. Stroke thickens to 2 at 16px and below.
- Decorative by default (`aria-hidden`); pass `label` when the icon stands alone and carries meaning.
