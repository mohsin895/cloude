# Button

The action control for everything from "Deploy server" to "Cancel"; one `primary` per view, for the thing the page exists to do.

## Variants
| Variant | Use for |
| --- | --- |
| `primary` | The single main action: checkout, deploy, pay. Brand plum in light, electric violet in dark. |
| `secondary` | Alternatives next to a primary: "View plans", "Back". |
| `soft` | Positive secondary actions in dense UI: "Add to cart", "Add mailbox". |
| `ghost` | Low-emphasis actions: "Cancel", toolbar actions. |
| `glass` | Actions placed over hero imagery or the 3D scene. |
| `danger` | Destructive actions, always behind a confirmation `Modal`. |
| `link` | Inline navigation that looks like text. |

## Rules
- Labels are verb-first, sentence case, 1–3 words: "Pay invoice", not "Click here to pay".
- `loading` keeps the label width (no layout jump), sets `aria-busy` and blocks double submits; use it for every request that charges money or provisions infrastructure.
- Sizes: `sm` 32px (tables, toolbars), `md` 40px (default), `lg` 48px (marketing CTAs, touch-first forms).
- Never disable a button without saying why nearby; prefer showing the validation error on submit.
- For links styled as buttons use `buttonVariants()` on an `<a>` so semantics stay correct.
