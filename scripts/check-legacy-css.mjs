#!/usr/bin/env node
/**
 * npm run check:legacy-css — will the built CSS draw on Safari 15.4?
 * (QA B-21, Dec 2026; docs/browser-support.md)
 *
 * Fails (exit 1), listing each one, when the CSS has:
 *  - an oklch() / color-mix() declaration with no plain value of the same
 *    property before it, for the same selector in the same @media/@layer —
 *    or, for a custom property, none in the `@supports not (color: oklch(…))`
 *    block;
 *  - a gradient colour space (`in oklab`) outside
 *    @supports (background-image: linear-gradient(in lab, …));
 *  - a range media query (width >= 40rem), CSS nesting, or calc(infinity).
 *
 * The rules are vite-plugins/legacy-safari.js's findProblems(), the same the
 * build logs.
 *
 *   node scripts/check-legacy-css.mjs [file.css …]   (default: the CSS in public/build/manifest.json)
 */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import postcss from 'postcss';
import { findProblems } from '../vite-plugins/legacy-safari.js';

// The CSS the build ships, from its manifest — not every file in assets/,
// which keeps older builds' files around.
function shipped() {
    try {
        const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'));
        const css = new Set();
        for (const entry of Object.values(manifest)) {
            if (entry.file?.endsWith('.css')) css.add(entry.file);
            for (const f of entry.css ?? []) css.add(f);
        }

        return [...css].map((f) => join('public/build', f));
    } catch {
        return [];
    }
}

const files = process.argv.slice(2).length ? process.argv.slice(2) : shipped();

if (files.length === 0) {
    console.error('No CSS found — run npm run build first.');
    process.exit(1);
}

let failed = false;
for (const file of files) {
    const problems = findProblems(postcss.parse(readFileSync(file, 'utf8')));
    console.log(`${problems.length ? 'FAIL' : 'ok  '}  ${file}: ${problems.modern} oklch()/color-mix() declarations, ${problems.length} problem(s) for Safari 15.4`);
    for (const p of problems.slice(0, 60)) {
        console.log(`      ${p.kind}: ${p.text}`);
    }
    if (problems.length > 60) {
        console.log(`      … and ${problems.length - 60} more`);
    }
    failed ||= problems.length > 0;
}

process.exit(failed ? 1 : 0);
