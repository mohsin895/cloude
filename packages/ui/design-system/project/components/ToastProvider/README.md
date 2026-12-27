# ToastProvider

Hosts toast notifications; wrap the app once and call `useToast().toast({ tone, title, description, action })`.

- Toasts confirm what the person just did ("Server rebooted"). They are announced through a polite live region.
- Success and info auto-dismiss after 5s; errors stay until dismissed. At most 4 on screen.
- Never put the only path to an action in a toast; it can disappear before people reach it.
