# Field

Wraps any form control with a visible label, an optional hint and an error, and wires `id`, `aria-describedby`, `aria-invalid` and `required` automatically.

- Every input sits in a `Field`. Never use placeholder text as the label.
- Hints say what is accepted; errors say how to fix it ("Enter an email address like name@company.com"), not just that it failed.
- An error replaces the hint while shown. Mark required fields with `required`; the asterisk is visual, the attribute is what assistive tech reads.
