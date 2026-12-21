/*
 * Director Attendance on a phone, in a headless DOM — as JSON on stdout.
 * Driven by tests/Feature/PhoneSortTest.php.
 *
 * The page believes it is 390px wide (matchMedia answers yes to the phone
 * query), so the register is drawn as cards. The order of the cards is read
 * back as it opens, after pressing Name, after pressing Name again, and after
 * pressing LAN.
 *
 *   node tests/js/phone-sort.cjs <rendered.html> <alpine cdn.js>
 */
const fs = require('fs');
const { JSDOM, VirtualConsole } = require('jsdom');

const [, , pagePath, alpinePath] = process.argv;

let html = fs.readFileSync(pagePath, 'utf8');
const alpine = fs.readFileSync(alpinePath, 'utf8');

const stub = `
window.matchMedia = query => ({ matches: /max-width:\\s*(767|639)/.test(query), media: query, onchange: null, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {}, dispatchEvent() { return false; } });
if (! window.requestIdleCallback) window.requestIdleCallback = fn => setTimeout(() => fn({ didTimeout: false, timeRemaining: () => 50 }), 0);
try { localStorage.setItem('attendance.view', 'sheet'); } catch {}
document.addEventListener('alpine:init', () => {
    if (! Alpine.store) return;
});`;

html = html
    .replace(/<link[^>]+(preload|modulepreload|stylesheet)[^>]*>/g, '')
    .replace(/<script type="module"[^>]*><\/script>/g, '')
    .replace(/<head([^>]*)>/, (m) => m + '<script>' + stub + '</script>')
    .replace('</body>', () => '<script>' + alpine + '</script></body>');

const vc = new VirtualConsole();
vc.on('jsdomError', () => {});

const dom = new JSDOM(html, { runScripts: 'dangerously', pretendToBeVisual: true, virtualConsole: vc, url: 'http://127.0.0.1/attendance' });
const { window } = dom;
const tick = (ms = 60) => new Promise(resolve => setTimeout(resolve, ms));

(async () => {
    for (let i = 0; i < 8; i++) await tick();
    const doc = window.document;
    const errors = [];

    const order = () => [...doc.querySelectorAll('article')]
        .map(a => (a.querySelector('a')?.textContent || '').trim() + '#' + (a.querySelector('[title="Learner account number"]')?.textContent || '').trim())
        .filter(Boolean);
    const press = async (column) => {
        const b = doc.querySelector(`[data-phone-sort] [data-sort="${column}"]`);
        if (! b) { errors.push('no ' + column + ' button'); return; }
        b.click();
        for (let i = 0; i < 3; i++) await tick();
    };
    const pressed = () => [...doc.querySelectorAll('[data-phone-sort] [data-sort]')].map(b => b.dataset.sort + ':' + b.getAttribute('aria-pressed'));

    const result = { errors };
    result.buttons = [...doc.querySelectorAll('[data-phone-sort] [data-sort]')].map(b => b.dataset.sort);
    result.atFirst = order();
    result.pressedAtFirst = pressed();
    await press('name');
    result.byName = order();
    result.pressedByName = pressed();
    await press('name');
    result.byNameReversed = order();
    await press('lan');
    result.byLan = order();

    process.stdout.write(JSON.stringify(result));
    process.exit(0);
})().catch((e) => {
    process.stdout.write(JSON.stringify({ errors: [String(e && e.stack || e)] }));
    process.exit(0);
});
