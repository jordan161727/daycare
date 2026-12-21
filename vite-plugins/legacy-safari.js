/**
 * The app's CSS on Safari / iPadOS 15.4 – 16.3 (QA B-21, Dec 2026).
 * See docs/browser-support.md for the why; in short:
 *
 *   Safari 15.4 is the floor. It is the first with cascade layers (@layer),
 *   which all of Tailwind v4 sits in; below it the page cannot be styled and
 *   the old-browser banner is all that shows. From 15.4 to 16.3 the app
 *   works, given the three steps below. 16.4+ never sees any of it.
 *
 * One function, legacyCss(), run on the dev server's CSS AND on the build's,
 * so what is tested locally is what ships:
 *
 *  1. Lightning CSS with Safari 15.4 among its targets. Tailwind already runs
 *     Lightning CSS on the build, but aimed at Safari 16.4 and only on build;
 *     on the dev server its output still has CSS nesting (&:hover, dark:),
 *     range media queries (width >= 40rem) and calc(infinity * 1px), none of
 *     which Safari 15 reads. This lowers them to plain rules, min-width and a
 *     large number.
 *
 *  2. A PostCSS pass for what Lightning CSS cannot know:
 *     - a gradient colour space (`--tw-gradient-position: to right in oklab`,
 *       from bg-gradient-to-*) is a custom property, so no browser rejects it
 *       up front — Safari 15 just loses the whole gradient. The plain
 *       direction goes first, the `in oklab` behind
 *       @supports (background-image: linear-gradient(in lab, red, red)).
 *     - a color-mix() with no plain value before it (Tailwind gives nearly
 *       every one a hex first) gets its first colour as the fallback.
 *
 *  3. The palette: Tailwind keeps every colour in oklch() theme variables,
 *     which Safari before 16.4 cannot read, so every var() of one is invalid.
 *     One block, unlayered and last, re-declares each in sRGB hex, inside
 *     @supports not (color: oklch(0 0 0)) so a modern browser skips it and
 *     keeps the exact colours (oklch-fallback.js).
 *
 * Why not @csstools/postcss-oklab-function + postcss-color-mix-function, or
 * Lightning CSS targets alone: all three convert a colour written in a
 * declaration, but Tailwind v4 writes almost every colour once, in a theme
 * variable, and reads it through var(). A custom property's value is not
 * checked until it is used, so a fallback declared before it is overwritten
 * by the oklch() one and never used. Tried: Lightning CSS with Safari 15.4
 * targets changed 20 bytes of the 207 KB build. The @supports-not block is
 * what reaches the variables.
 *
 * findProblems() is the same check `npm run check:legacy-css` makes.
 */
import { transform } from 'lightningcss';
import postcss from 'postcss';
import { fallbacksFor } from './oklch-fallback.js';

/** Safari 15.4, in Lightning CSS's version encoding. */
export const SAFARI_FLOOR = (15 << 16) | (4 << 8);

/** Tailwind v4's own targets, with Safari / iOS lowered to the floor. */
export const TARGETS = { chrome: 111 << 16, edge: 111 << 16, firefox: 128 << 16, safari: SAFARI_FLOOR, ios_saf: SAFARI_FLOOR };

const MODERN_COLOUR = /\b(oklch|oklab|color-mix|lab|lch)\(/i;
const GRADIENT_SPACE = /(^|\s)in\s+(?:oklab|oklch|srgb|srgb-linear|lab|lch|hsl|hwb|display-p3|xyz)(?:\s+(?:shorter|longer|increasing|decreasing)\s+hue)?\s*$/i;
const RANGE_MEDIA = /\(\s*[\w-]+\s*[<>]=?|[<>]=?\s*[\w-]+\s*\)/;
const GRADIENT_SUPPORTS = '(background-image:linear-gradient(in lab,red,red))';

function isColourSupports(node) {
    return node.type === 'atrule' && node.name === 'supports' && MODERN_COLOUR.test(node.params) && ! /^\s*not\b/i.test(node.params);
}

function isGradientSupports(node) {
    return node.type === 'atrule' && node.name === 'supports' && /linear-gradient\(\s*in\s/i.test(node.params) && ! /^\s*not\b/i.test(node.params);
}

function isLegacyBlock(node) {
    return node.type === 'atrule' && node.name === 'supports' && /^\s*not\s*\(\s*color\s*:\s*oklch/i.test(node.params);
}

function within(node, test) {
    for (let p = node.parent; p; p = p.parent) {
        if (test(p)) {
            return p;
        }
    }

    return null;
}

/** @media / @layer chain around a node, leaving out colour @supports. */
function contextOf(node) {
    const parts = [];
    for (let p = node.parent; p && p.type !== 'root'; p = p.parent) {
        if (p.type === 'atrule' && ! isColourSupports(p) && ! isGradientSupports(p)) {
            parts.unshift('@' + p.name + ' ' + p.params);
        }
    }

    return parts.join(' > ');
}

function selectorOf(decl) {
    return decl.parent.type === 'rule' ? decl.parent.selector : '@' + (decl.parent.name ?? 'root');
}

/**
 * Everything in a stylesheet Safari 15.4 would not draw, as
 * { kind, node, text }. Empty means the stylesheet is safe.
 */
export function findProblems(root) {
    const plain = new Set();
    const legacyVars = new Set();
    const problems = [];
    let modern = 0;

    root.walkDecls((decl) => {
        if (within(decl, isLegacyBlock) && decl.prop.startsWith('--') && ! MODERN_COLOUR.test(decl.value)) {
            legacyVars.add(decl.prop);
        }
    });

    root.walk((node) => {
        if (node.type === 'atrule' && node.name === 'media' && RANGE_MEDIA.test(node.params)) {
            problems.push({ kind: 'range-media', node, text: '@media ' + node.params });
        }

        if (node.type === 'rule' && node.parent?.type === 'rule') {
            problems.push({ kind: 'nesting', node, text: node.parent.selector + ' { ' + node.selector + ' { … } }' });
        }

        if (node.type !== 'decl' || within(node, isLegacyBlock)) {
            return;
        }

        if (/\binfinity\b/i.test(node.value)) {
            problems.push({ kind: 'infinity', node, text: `${selectorOf(node)} { ${node.prop}: ${node.value} }` });
        }

        if (node.prop === '--tw-gradient-position' && GRADIENT_SPACE.test(node.value) && ! within(node, isGradientSupports)) {
            problems.push({ kind: 'gradient-space', node, text: `${selectorOf(node)} { ${node.prop}: ${node.value} }` });
        }

        const key = contextOf(node) + '|' + selectorOf(node) + '|' + node.prop;
        if (! MODERN_COLOUR.test(node.value)) {
            plain.add(key);

            return;
        }

        modern++;
        if (plain.has(key) || (node.prop.startsWith('--') && legacyVars.has(node.prop))) {
            return;
        }

        problems.push({ kind: 'colour', node, text: `${selectorOf(node)} { ${node.prop}: ${node.value.slice(0, 90)} }` });
    });

    problems.modern = modern;

    return problems;
}

/** Gradient colour spaces behind @supports, the plain direction first. */
function splitGradientSpaces(root) {
    let count = 0;
    root.walkDecls('--tw-gradient-position', (decl) => {
        const rule = decl.parent;
        if (! GRADIENT_SPACE.test(decl.value) || within(decl, isGradientSupports) || rule.type !== 'rule') {
            return;
        }

        const modern = postcss.atRule({ name: 'supports', params: GRADIENT_SUPPORTS });
        modern.append(postcss.rule({ selector: rule.selector }).append(decl.clone()));
        // A linear gradient with no direction runs top to bottom; an empty
        // position would leave linear-gradient(, …), which draws nothing.
        decl.value = decl.value.replace(GRADIENT_SPACE, '').trim() || 'to bottom';
        rule.after(modern);
        count++;
    });

    return count;
}

/** color-mix(in X, A p%, transparent) with nothing plain before it: A goes first. */
function fillColourGaps(root) {
    let count = 0;
    for (const problem of findProblems(root)) {
        if (problem.kind !== 'colour' || problem.node.prop.startsWith('--')) {
            continue;
        }
        const decl = problem.node;
        const m = /^color-mix\(\s*in\s+[\w-]+\s*,\s*(.+?)\s+[\d.]+%\s*,\s*transparent\s*\)$/i.exec(decl.value.trim());
        if (! m || MODERN_COLOUR.test(m[1])) {
            continue;
        }

        const supports = within(decl, isColourSupports);
        if (supports) {
            supports.before(postcss.rule({ selector: decl.parent.selector }).append(decl.clone({ value: m[1] })));
        } else {
            decl.cloneBefore({ value: m[1] });
        }
        count++;
    }

    return count;
}

/**
 * The whole step. Returns the CSS and what it did, plus anything it could not
 * make safe (`problems`), for the build log.
 */
export function legacyCss(css, { minify = false, filename = 'app.css' } = {}) {
    const lowered = transform({
        filename,
        code: Buffer.from(css),
        minify,
        targets: TARGETS,
        errorRecovery: true,
    }).code.toString();

    const root = postcss.parse(lowered);
    const gradients = splitGradientSpaces(root);
    const gaps = fillColourGaps(root);
    let out = root.toString();

    const { block, count } = fallbacksFor(out);
    if (block) {
        out += '\n/* oklch fallbacks for Safari 15.4 – 16.3 (vite-plugins/legacy-safari.js) */\n' + block + '\n';
    }

    return { css: out, palette: count, gradients, gaps, problems: findProblems(postcss.parse(out)) };
}

/**
 * The Vite plugin. Listed after tailwindcss(): on the dev server its
 * transform runs right after Tailwind's (both "pre"); on build it rewrites
 * the finished CSS files.
 */
export default function legacySafari() {
    let command = 'build';

    return {
        name: 'legacy-safari',
        enforce: 'pre',
        configResolved(config) {
            command = config.command;
        },
        transform(code, id) {
            if (command !== 'serve' || ! /\/resources\/css\/[^?]+\.css(\?|$)/.test(id.replace(/\\/g, '/')) || /[?&](raw|url)\b/.test(id)) {
                return null;
            }

            return { code: legacyCss(code, { filename: id }).css, map: null };
        },
        generateBundle(_, bundle) {
            if (command !== 'build') {
                return;
            }
            for (const file of Object.values(bundle)) {
                if (file.type !== 'asset' || ! file.fileName.endsWith('.css')) {
                    continue;
                }

                const result = legacyCss(String(file.source), { minify: true, filename: file.fileName });
                file.source = result.css;
                this.info(`${file.fileName}: Safari 15.4 — ${result.palette} palette colours, ${result.gradients} gradient(s), ${result.gaps} colour gap(s) given fallbacks`);
                for (const p of result.problems.slice(0, 20)) {
                    this.warn(`${file.fileName}: still not safe on Safari 15.4 — ${p.kind}: ${p.text}`);
                }
            }
        },
    };
}
