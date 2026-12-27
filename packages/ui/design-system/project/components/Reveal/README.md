# Reveal

Animates content once as it scrolls into view using a named preset (`fadeIn`, `fadeUp`, `scaleIn`, `slideInRight`, `blurIn`). With reduced motion on, content renders in place with no animation.

- Use on marketing sections and the first paint of dashboards, not on every element. `Stagger` + `StaggerItem` for lists; `CountUp` for headline numbers.
- Wrap the app in `MotionProvider` once so every motion component honours the OS setting.
