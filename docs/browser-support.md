# Browser support

**Floor: Safari / iPadOS 15.4** (also Chrome 99+, Firefox 97+). QA B-21, Dec 2026.

Some of the centre's iPads (kiosk/clock and room tablets) stop at iPadOS 15 and cannot update.

## Why 15.4

All of Tailwind v4's CSS sits in cascade layers (`@layer theme, base, components, utilities`). Safari only understands `@layer` from 15.4. Below that, it skips every layered rule, so the page is unstyled, and no fallback can fix that. Those browsers see only the old-browser banner (`resources/views/components/old-browser-banner.blade.php`). The banner shows only where `window.CSSLayerBlockRule` is missing.

From **15.4 to 16.3** the app works. These versions lack `oklch()`, `color-mix()`, `@property` and gradient colour spaces, and the build gives each a fallback (below). **16.4+** gets exactly the same CSS as before, because every fallback is skipped there.

## How the fallbacks are made

The fallbacks come from `vite-plugins/legacy-safari.js`. It runs on the dev server (`npm run dev`) and on the build (`npm run build`), so what you test locally is what ships.

1. **Lightning CSS, Safari 15.4 target.** It lowers CSS nesting (`&:hover`, `dark:`), range media queries (`width >= 40rem`) and `calc(infinity * 1px)`. Tailwind already did this on the build, but only for Safari 16.4 and never on the dev server.
2. **Palette.** Tailwind keeps every colour in an `oklch()` variable. One block at the end re-declares each in sRGB hex, inside `@supports not (color: oklch(0 0 0))`, so modern browsers skip it.
3. **Opacity utilities** (`bg-blue-600/20` and the like). Tailwind already writes a hex value first and puts the `color-mix()` inside `@supports`. Any `color-mix()` left without one gets its colour as the fallback.
4. **Gradients** (`bg-gradient-to-*`). Their `in oklab` interpolation sits behind `@supports`, with a plain gradient first.

Why not `@csstools/postcss-oklab-function` or `postcss-color-mix-function`: they add a fallback before a declaration. Tailwind v4 writes nearly every colour once, as a CSS variable, and a fallback declared before a variable is simply overwritten. Only the `@supports not` block reaches the variables.

JS: `build.target` includes `safari15`. Our code, and the libraries bundled in it, use nothing Safari 15.4 lacks. Wake Lock (16.4) and `checkVisibility` (17.4) are guarded.

## Checking it

- `npm run check:legacy-css` checks the shipped CSS and fails on any `oklch()`/`color-mix()` without a plain fallback before it. It also fails on gradient colour spaces outside `@supports`, range media queries, nesting and `calc(infinity)`.
- `tests/Feature/OklchFallbackBuildTest.php` runs the same check in the test suite.

## What degrades on 15.4–16.3 (by design, nothing breaks)

| Feature | On Safari 15.4–16.3 |
|---|---|
| `@starting-style` (entrance animations) | No entrance animation; the element simply appears. |
| `scrollbar-width` / `scrollbar-color` | Default scrollbars. |
| `content-visibility` | Ignored; only a speed hint. |
| `overscroll-behavior` (16.0) | The page may bounce when scrolled past the end. |
| `rtl:` variant (`:dir()`) | Not used in the app. |
| Colours | Nearest sRGB colour instead of the wider-gamut `oklch()`. Indistinguishable on an iPad screen. |
| `inert` attribute (15.5) | Not used in the app. |

`:has()`, `dvh`, `aspect-ratio`, `gap`, `inset`, `translate`/`scale`/`rotate`, `backdrop-filter`/`mask` (prefixed in the build), `<dialog>`, `structuredClone`, `Array.prototype.at`, `Object.hasOwn` and `crypto.randomUUID` all work from 15.4.

## Checking on a real iPad

- **Mac + iPad:** on the iPad, turn on Settings › Safari › Advanced › Web Inspector. Connect it by cable, open the page in Safari on the iPad, then on the Mac open Safari › Develop › [the iPad] › [the page]. The Console shows JS errors; the Elements tab shows which CSS rules apply.
- **BrowserStack (Live):** pick an iPad on iPadOS 15 (15.4 or later). Use the BrowserStack Local tunnel for a local site, or open the staging URL directly.
- Check `/login`, `/clock` (keypad borders, PIN dots, the coloured messages after a wrong PIN and after clocking in), `/room`, `/staff/kiosk`, `/check-in`, `/dashboard` and `/attendance`. The orange "too old" banner must not show on 15.4+.
