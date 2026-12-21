/*
 * Staff attendance catching up with another device, in a headless DOM — as JSON
 * on stdout. Driven by tests/Feature/StaffAttendanceLiveSyncTest.php.
 *
 * The page as first drawn is loaded; /live-sync is made to answer with a
 * higher number and the page's own address with a fresh copy (drawn after a
 * staff member clocked in). Then live sync is asked once and the result read back:
 * did the live list change, did anything try to reload the page, and did a
 * dialog left open on the page stay open.
 *
 *   node tests/js/timesheet-swap.cjs <first.html> <fresh.html> <alpine cdn.js> <url>
 */
const fs = require('fs');
const { JSDOM, VirtualConsole } = require('jsdom');

const [, , firstPath, freshPath, alpinePath, url] = process.argv;

let html = fs.readFileSync(firstPath, 'utf8');
const fresh = fs.readFileSync(freshPath, 'utf8');
const alpine = fs.readFileSync(alpinePath, 'utf8');

// In <head>, before live sync wraps window.fetch: a fetch that answers the
// two questions live sync asks, and counts every other request.
const fetchStub = `<script>
window.__asked = [];
window.__fresh = ${JSON.stringify(fresh).replace(/<\//g, '<\\/')};
window.fetch = async function (input) {
    const u = String(input);
    window.__asked.push(u);
    const headers = { get: () => null };
    if (u.includes('/live-sync')) return { ok: true, redirected: false, headers, json: async () => ({ v: 999999 }) };
    window.__parts = window.__parts || [];
    window.__parts.push((arguments[1] && arguments[1].headers && arguments[1].headers['X-Live-Sync-Parts']) || null);
    return { ok: true, redirected: false, headers, text: async () => window.__fresh };
};
</script>`;

const stub = `
if (! window.matchMedia) window.matchMedia = q => ({ matches: false, media: q, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} });
document.addEventListener('alpine:init', () => {
    Alpine.data('appShell', () => ({ mobileOpen: false, collapsed: false, dark: false }));
});`;

html = html
    .replace(/<link[^>]+(preload|modulepreload|stylesheet)[^>]*>/g, '')
    .replace(/<script type="module"[^>]*><\/script>/g, '')
    .replace(/<head([^>]*)>/, (m) => m + fetchStub)
    .replace('</body>', () => '<script>' + stub + '</script><script>' + alpine + '</script></body>');

const errors = [];
let navigations = 0;
const vc = new VirtualConsole();
vc.on('jsdomError', (e) => { if (/navigation/i.test(String(e && e.message))) navigations++; });

const dom = new JSDOM(html, { runScripts: 'dangerously', pretendToBeVisual: true, virtualConsole: vc, url });
const { window } = dom;
const tick = (ms = 60) => new Promise(resolve => setTimeout(resolve, ms));

(async () => {
    for (let i = 0; i < 6; i++) await tick();
    const doc = window.document;
    if (! window.liveSync) errors.push('live sync did not start');
    if (typeof window.liveSync?.swap !== 'function') errors.push('no liveSync.swap');

    const text = (sel) => doc.querySelector(sel)?.textContent.replace(/\s+/g, ' ').trim() ?? null;
    const read = () => ({ cards: text('[data-live-cards]'), row: text('[data-live-row]'), grid: !! doc.querySelector('[data-live-sync-swap="staff-grid"]') });
    const result = { errors, before: read() };

    // Somebody has a dialog open and has just clicked: a reload would
    // throw it away, an in-place swap must not.
    const dialog = doc.createElement('div');
    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('data-test-dialog', '');
    dialog.textContent = 'Open dialog';
    doc.body.appendChild(dialog);
    window.dispatchEvent(new window.Event('pointerdown'));

    await window.liveSync.ask();
    for (let i = 0; i < 4; i++) await tick();

    result.after = read();
    result.liveShown = doc.querySelector('[data-live]').style.display !== 'none';
    result.partsAsked = (window.__parts || []).slice();
    result.gridStale = doc.querySelector('[data-live-sync-swap="staff-grid"]').hasAttribute('data-live-sync-stale');
    // Switching to History draws the grid that was skipped.
    doc.querySelector('button.vt:nth-child(2)').click();
    for (let i = 0; i < 4; i++) await tick();
    result.partsAfterHistory = window.__parts.slice(result.partsAsked.length);
    result.gridStaleAfter = doc.querySelector('[data-live-sync-swap="staff-grid"]').hasAttribute('data-live-sync-stale');
    result.navigations = navigations;
    result.dialogStillOpen = !! doc.querySelector('[data-test-dialog]');
    result.bar = !! doc.querySelector('[data-live-sync-bar]');
    result.version = window.liveSync.version;
    result.fetchedPage = window.__asked.some(u => ! u.includes('/live-sync'));

    process.stdout.write(JSON.stringify(result));
    window.close();
    // The page's minute timers would keep node running.
    process.exit(0);
})().catch((e) => {
    process.stdout.write(JSON.stringify({ errors: [String(e && e.stack || e)] }));
    process.exit(0);
});
