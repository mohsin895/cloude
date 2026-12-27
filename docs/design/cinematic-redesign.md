# Cinematic 3D redesign (public website)

What changed on the home page:
- 3D hero backdrop (packages/ui/src/motion/three/HeroScene.tsx): floating server slabs linked by light streams, travelling data pulses and a particle field. The camera follows the pointer and dollies out and orbits as you scroll.
- Scroll-scrubbed hero (apps/web/components/home/HomeHero.tsx, GSAP ScrollTrigger): the copy drifts and fades, the globe dims, the backdrop sinks. No transforms are placed on the globe's ancestors because its WebGL canvas measures its own box.
- 3D tilt cards (Tilt3D) with a pointer spotlight on the product cards; a service marquee under the hero linking to the real product pages; a scroll progress bar; animated aurora light in the hero and the closing call to action; section headers reveal on scroll.
- Colours come from the existing brand tokens, so light and dark themes both work.

Performance and accessibility:
- Three.js loads after first paint (idle callback), only when WebGL is available and not on data-saver or very low-power devices; phones get a lighter scene. The scene pauses off-screen and in hidden tabs.
- prefers-reduced-motion: one still frame, no marquee animation, no tilt, no aurora drift, no progress bar, GSAP skipped. Scene layers are aria-hidden and ignore pointer events.
- No data was added; every number still comes from the API.

Verified: type-check, Vitest (28), full Playwright suite (61/62 in the full run, the email spec passes when run alone), screenshots in light and dark.
Not measured: real-GPU frame rate and Core Web Vitals (the sandbox renders WebGL in software).

Second pass (all public pages): shared buttons (gradient, glow, shine sweep, lift), feature/plan/testimonial/pricing grids (scroll-driven rise, hover lift), inner page heroes (aurora, entrance, floating illustration), FAQ open animation. Everything is disabled under prefers-reduced-motion. Full Playwright suite: 62/62.

Third pass (text, grid, section effects on every public page): word-by-word headline reveal (SplitText, keeps one aria-label), animated eyebrow line, glowing badges, animated link underlines, dotted-grid and aurora section backdrops with a gradient top rule, 3D-tilt feature cards. All disabled under prefers-reduced-motion.
