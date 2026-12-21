/*
 * Add child on an iPhone / iPad, in a headless DOM — as JSON on stdout.
 * Driven by tests/Feature/UnsavedChangesOnIosTest.php.
 *
 * iOS Safari never shows beforeunload, so this reads the two things that do
 * work there: the app's own "leave anyway?" dialog on a link and on Back,
 * and the draft kept in localStorage and offered back when the page opens
 * again.
 *
 *   node tests/js/leave-guard.cjs <rendered.html> <alpine cdn.js> <url>
 */
const fs = require('fs');
const { JSDOM, VirtualConsole } = require('jsdom');

const [, , pagePath, alpinePath, url] = process.argv;
const raw = fs.readFileSync(pagePath, 'utf8');
const alpine = fs.readFileSync(alpinePath, 'utf8');

const stub = `
if (! window.matchMedia) window.matchMedia = q => ({ matches: false, media: q, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} });
document.addEventListener('alpine:init', () => {
    Alpine.data('appShell', () => ({ mobileOpen: false, collapsed: false, dark: false }));
});`;

const page = (seed) => raw
    .replace(/<link[^>]+(preload|modulepreload|stylesheet)[^>]*>/g, '')
    .replace(/<script type="module"[^>]*><\/script>/g, '')
    .replace(/<head([^>]*)>/, (m) => m + (seed ? '<script>' + seed + '</script>' : ''))
    .replace('</body>', () => '<script>' + stub + '</script><script>' + alpine + '</script></body>');

const tick = (ms = 60) => new Promise(resolve => setTimeout(resolve, ms));

const open = (seed) => {
    let navigations = 0;
    const vc = new VirtualConsole();
    vc.on('jsdomError', (e) => { if (/navigation/i.test(String(e && e.message))) navigations++; });
    const dom = new JSDOM(page(seed), { runScripts: 'dangerously', pretendToBeVisual: true, virtualConsole: vc, url });
    return { window: dom.window, navs: () => navigations };
};

(async () => {
    const errors = [];
    const result = { errors };

    // ---- 1. typing, a link, Back ----------------------------------------
    const a = open();
    let w = a.window;
    for (let i = 0; i < 8; i++) await tick();
    let doc = w.document;
    const form = doc.querySelector('form[data-child-draft]');
    if (! form) { errors.push('no draft form'); throw new Error('no form'); }
    const key = form.dataset.childDraft;
    result.key = key;
    if (! w.leaveGuard) errors.push('no leaveGuard');

    const name = form.querySelector('[name="first_name"]');
    const startLength = w.history.length;
    name.value = 'Ava';
    name.dispatchEvent(new w.Event('input', { bubbles: true }));
    await tick(600);

    const stored = JSON.parse(w.localStorage.getItem(key) || 'null');
    result.draftSaved = !! stored && stored.pairs.some(([k, v]) => k === 'first_name' && v === 'Ava');
    result.draftHasToken = !! stored && stored.pairs.some(([k]) => k === '_token' || k === 'photo' || k === '_idem');
    result.historyPushed = w.history.length === startLength + 1;

    // A sidebar link to another page of the app.
    const link = [...doc.querySelectorAll('a[href]')].find(x => ! form.contains(x) && /\/dashboard$|\/children$/.test(new w.URL(x.href).pathname) && ! x.closest('[data-cancel-form]'));
    if (! link) errors.push('no link out');
    const click = new w.MouseEvent('click', { bubbles: true, cancelable: true, button: 0 });
    link?.dispatchEvent(click);
    await tick();
    result.linkHeld = click.defaultPrevented && !! doc.querySelector('[data-leave-dialog]');
    result.dialogText = doc.querySelector('[data-leave-dialog]')?.textContent.replace(/\s+/g, ' ').trim() ?? null;
    doc.querySelector('[data-leave-stay]')?.click();
    await tick();
    result.stayed = ! doc.querySelector('[data-leave-dialog]') && a.navs() === 0 && name.value === 'Ava';

    // Back.
    w.history.back();
    await tick(200);
    result.backHeld = !! doc.querySelector('[data-leave-dialog]');
    // The dialog takes focus, which fires change on the box just left: that
    // must not push a fresh entry under the dialog (B-23, the Back loop).
    const lenUnderDialog = w.history.length;
    name.dispatchEvent(new w.Event('change', { bubbles: true }));
    await tick(50);
    result.noPushUnderDialog = w.history.length === lenUnderDialog;
    doc.querySelector('[data-leave-stay]')?.click();
    await tick(200);
    result.backStayed = ! doc.querySelector('[data-leave-dialog]') && w.history.length >= startLength + 1;

    // Leave anyway, through the link this time.
    link?.dispatchEvent(new w.MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }));
    await tick();
    doc.querySelector('[data-leave-go]')?.click();
    await tick();
    result.leftOnLeave = a.navs() > 0;
    // Nothing holds the page once Leave anyway is pressed: no browser prompt after the app's.
    const bu = new w.Event('beforeunload', { cancelable: true });
    w.dispatchEvent(bu);
    result.beforeunloadAfterLeave = bu.defaultPrevented;
    result.dirtyAfterLeave = w.Alpine.$data(form).dirty;
    result.draftKeptOnLeave = (w.localStorage.getItem(key) || '').includes('Ava');
    w.close();

    // ---- 2. the page opened again with that draft on the device ------------
    const seed = 'try { localStorage.setItem(' + JSON.stringify(key) + ', ' + JSON.stringify(JSON.stringify(stored)) + '); } catch (e) {}';
    const b = open(seed);
    w = b.window;
    for (let i = 0; i < 8; i++) await tick();
    doc = w.document;
    const offer = doc.querySelector('[data-draft-offer]');
    result.offered = !! offer && ! offer.hidden && offer.style.display !== 'none';
    result.offerText = offer?.textContent.replace(/\s+/g, ' ').trim() ?? null;
    result.beforeRestore = doc.querySelector('[name="first_name"]').value;
    doc.querySelector('[data-draft-restore]')?.click();
    await tick(200);
    result.restored = doc.querySelector('[name="first_name"]').value;
    result.offerGone = offer.hidden;
    result.alpineSawIt = w.Alpine.$data(doc.querySelector('form[data-child-draft]')).firstName ?? null;
    w.close();

    // ---- 3. Discard ----------------------------------------------------
    const c = open(seed);
    w = c.window;
    for (let i = 0; i < 8; i++) await tick();
    w.document.querySelector('[data-draft-discard]')?.click();
    await tick();
    result.discarded = w.localStorage.getItem(key) === null && w.document.querySelector('[name="first_name"]').value === '';
    w.close();

    // ---- 4. Cancel throws the draft away (B-29) --------------------------
    // Typed, saved once, typed again so a save is still waiting, then
    // Cancel: no dialog, no browser prompt, and nothing left on the device.
    const d = open();
    w = d.window;
    for (let i = 0; i < 8; i++) await tick();
    doc = w.document;
    const cf = doc.querySelector('form[data-child-draft]');
    const first = cf.querySelector('[name="first_name"]');
    first.value = 'Bo';
    first.dispatchEvent(new w.Event('input', { bubbles: true }));
    await tick(600);
    result.cancelHadDraft = (w.localStorage.getItem(key) || '').includes('Bo');
    first.value = 'Bon';
    first.dispatchEvent(new w.Event('input', { bubbles: true }));
    const cancel = [...doc.querySelectorAll('a[data-cancel-form]')].find(x => x.getClientRects !== undefined);
    result.cancelFound = !! cancel;
    cancel?.dispatchEvent(new w.MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }));
    await tick(700);
    result.cancelDialog = !! doc.querySelector('[data-leave-dialog]');
    result.cancelLeft = d.navs() > 0;
    const bu2 = new w.Event('beforeunload', { cancelable: true });
    w.dispatchEvent(bu2);
    result.cancelPrompt = bu2.defaultPrevented;
    result.cancelDraftLeft = w.localStorage.getItem(key);
    w.close();

    // ---- 5. iOS: hidden page, Sign out, a script moving on, back-forward cache (QA B-22) ----
    const e5 = open();
    w = e5.window;
    for (let i = 0; i < 8; i++) await tick();
    doc = w.document;
    const f5 = doc.querySelector('form[data-child-draft]');
    const n5 = f5.querySelector('[name="first_name"]');
    n5.value = 'Cy';
    n5.dispatchEvent(new w.Event('input', { bubbles: true }));
    await tick(50);
    // The iPad switches app well inside the 400 ms: what was typed is kept at once.
    Object.defineProperty(doc, 'visibilityState', { value: 'hidden', configurable: true });
    doc.dispatchEvent(new w.Event('visibilitychange'));
    result.flushedOnHide = (w.localStorage.getItem(key) || '').includes('"Cy"');
    Object.defineProperty(doc, 'visibilityState', { value: 'visible', configurable: true });

    const signOut = doc.querySelector('form[data-leave-ask]');
    result.signOutFound = !! signOut && /logout/.test(signOut.action);
    const sub = new w.Event('submit', { bubbles: true, cancelable: true });
    signOut?.dispatchEvent(sub);
    await tick();
    result.signOutHeld = sub.defaultPrevented && !! doc.querySelector('[data-leave-dialog]');
    doc.querySelector('[data-leave-stay]')?.click();
    await tick();

    w.leaveGuard.go('/messages?child=1');
    await tick();
    result.scriptGoHeld = !! doc.querySelector('[data-leave-dialog]') && e5.navs() === 0;
    doc.querySelector('[data-leave-stay]')?.click();
    await tick();

    // Leave anyway, then Back restores the page from the cache: typing guards again.
    w.leaveGuard.go('/messages?child=1');
    await tick();
    doc.querySelector('[data-leave-go]')?.click();
    await tick();
    const ps = new w.Event('pageshow');
    Object.defineProperty(ps, 'persisted', { value: true });
    w.dispatchEvent(ps);
    n5.value = 'Cyd';
    n5.dispatchEvent(new w.Event('input', { bubbles: true }));
    await tick(100);
    result.guardsAfterBfcache = w.leaveGuard.isDirty();
    w.close();

    process.stdout.write(JSON.stringify(result));
    process.exit(0);
})().catch(error => { process.stdout.write(JSON.stringify({ errors: [String(error.stack || error)] })); process.exit(0); });
