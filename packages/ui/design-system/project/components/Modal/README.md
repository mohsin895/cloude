# Modal

A blocking dialog for a short, focused task or a confirmation, built on the native `<dialog>`: focus moves in and is trapped, the page behind is inert, Esc closes, and focus returns to the trigger.

- Title states the decision ("Terminate srv-sg-01?"); the description states the consequence.
- Destructive confirmations: `dismissible={false}`, the safe action on the left as ghost, the destructive action on the right as `danger`, both labelled with verbs.
- Keep it to one task. Anything with more than ~5 fields or that people compare against the page belongs in a `Drawer` or its own page.
- On phones the footer stacks with the primary action on top.
