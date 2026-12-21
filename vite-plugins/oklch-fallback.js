/**
 * Colour fallbacks for browsers without oklch() — Safari / iPadOS before
 * 16.4, Firefox before 128 (QA B-21, Dec 2026).
 *
 * Tailwind v4 keeps its whole palette in theme variables written in oklch()
 * (`--color-rose-500: oklch(…)`), and every utility reads them through
 * var(). A browser that cannot parse oklch() treats each var() as invalid,
 * so backgrounds, text and borders lose their colour on an older iPad —
 * even where Tailwind already gives an opacity utility a hex fallback ahead
 * of its color-mix().
 *
 * legacy-safari.js (the Vite plugin) appends one block to each CSS file:
 *
 *   @supports not (color: oklch(0 0 0)) { :root, :host { --color-rose-500: #ff2056; … } }
 *
 * — every oklch() variable, converted to sRGB hex. A browser that has
 * oklch() skips the block and keeps the exact colours; one that has not
 * gets the nearest sRGB colours. The block is unlayered and last, so it
 * wins over Tailwind's @layer theme.
 *
 * It also lists, at build time, any color-mix() or oklch() left outside a
 * variable with no fallback before it, so a new one is noticed rather than
 * silently broken on old iPads. Keep the old-browser banner: browsers before
 * Safari 15.4 do not understand @layer at all, and no colour fallback brings
 * those back.
 */

/** oklch(L C H [/ A]) → [r, g, b, a] in 0–255 (alpha 0–1), clipped to sRGB. */
export function oklchToRgb(text) {
    // A grey's hue is written "none" (no hue): read as 0.
    const m = /oklch\(\s*([\d.]+|none)(%?)\s+([\d.]+|none)(%?)\s+([\d.]+|none)(?:deg)?\s*(?:\/\s*([\d.]+|none)(%?))?\s*\)/i.exec(text);
    if (! m) {
        return null;
    }

    const num = (v) => (v === undefined || v.toLowerCase() === 'none' ? 0 : parseFloat(v));
    const L = num(m[1]) / (m[2] ? 100 : 1);
    const C = num(m[3]) * (m[4] ? 0.4 / 100 : 1);
    const h = (num(m[5]) * Math.PI) / 180;
    const alpha = m[6] === undefined ? 1 : num(m[6]) / (m[7] ? 100 : 1);

    const a = C * Math.cos(h);
    const b = C * Math.sin(h);

    const l = (L + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const mm = (L - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const s = (L - 0.0894841775 * a - 1.291485548 * b) ** 3;

    const linear = [
        4.0767416621 * l - 3.3077115913 * mm + 0.2309699292 * s,
        -1.2684380046 * l + 2.6097574011 * mm - 0.3413193965 * s,
        -0.0041960863 * l - 0.7034186147 * mm + 1.707614701 * s,
    ];

    const rgb = linear.map((x) => {
        const v = x <= 0.0031308 ? 12.92 * x : 1.055 * Math.max(x, 0) ** (1 / 2.4) - 0.055;

        return Math.round(Math.min(1, Math.max(0, v)) * 255);
    });

    return [...rgb, Math.min(1, Math.max(0, alpha))];
}

export function toHex([r, g, b, a]) {
    const hex = (n) => n.toString(16).padStart(2, '0');

    return '#' + hex(r) + hex(g) + hex(b) + (a < 1 ? hex(Math.round(a * 255)) : '');
}

/** The fallback block for a stylesheet, and anything still unprotected. */
export function fallbacksFor(css) {
    const vars = new Map();
    for (const m of css.matchAll(/(--[\w-]+)\s*:\s*(oklch\([^)]*\))/g)) {
        const rgb = oklchToRgb(m[2]);
        if (rgb) {
            vars.set(m[1], toHex(rgb));
        }
    }

    // Declarations (not variables) that use oklch() or color-mix() with no
    // plain value of the same property just before them, outside an
    // @supports that only a modern browser enters.
    const unprotected = [];
    const outsideSupports = css.replace(/@supports\s*\(color:\s*color-mix\([^)]*\)\)\s*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/g, '');
    for (const m of outsideSupports.matchAll(/([;{])\s*([a-z-]+)\s*:\s*((?:oklch|color-mix)\([^;}]*)/g)) {
        const before = outsideSupports.slice(Math.max(0, m.index - 300), m.index + 1);
        if (! new RegExp('[;{]\\s*' + m[2] + '\\s*:[^;}]*[;]?\\s*$').test(before.slice(0, -1) + ';')) {
            unprotected.push(m[2] + ': ' + m[3].slice(0, 60));
        }
    }

    const block = vars.size === 0 ? '' : '@supports not (color:oklch(0 0 0)){:root,:host{'
        + [...vars].map(([name, hex]) => name + ':' + hex).join(';') + '}}';

    return { block, count: vars.size, unprotected };
}
