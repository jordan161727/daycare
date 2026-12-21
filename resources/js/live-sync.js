/*
 * Every open screen keeps up with the others (client, 11 Dec 2026).
 *
 * Inlined into the layout's <head> (like centre-today.js), so it needs no
 * asset build and is in place before any page script sends a request.
 *
 * Every 10 seconds, while the page is on screen and online, it asks the
 * server for one number (/live-sync) that goes up whenever anybody saves
 * anything — see App\Services\LiveSync. When the number has moved:
 *
 *   - a page that can refresh its own data in place registers
 *     window.liveSyncRefresh (Teacher Attendance does) and that is called;
 *   - a page that marks parts of itself data-live-sync-swap="name" (the
 *     Dashboard, 15 Dec 2026) has just those parts drawn again in place,
 *     from a fresh copy of the page: no reload, nothing else on it moves;
 *   - any other page redraws itself, but only when nobody is in the middle
 *     of something: no box being typed in, no form with unsaved changes, no
 *     dialog open, nothing touched in the last few seconds. Otherwise a small
 *     bar says the screen is out of date and offers Refresh, and the page
 *     redraws itself the moment it is left alone.
 *
 * The page's own saves come back with the new number (X-Live-Sync), so a
 * screen does not redraw for the change it just made itself.
 *
 * Pages opt out with <meta name="live-sync" content="off">, and a part of a
 * page can say it is busy with data-live-sync-busy.
 */
(() => {
    const meta = document.querySelector('meta[name="live-sync-version"]');
    if (! meta) return;
    // Every browser has fetch; a test harness (jsdom) may not. Do nothing there.
    if (typeof window.fetch !== 'function') return;
    if (document.querySelector('meta[name="live-sync"][content="off"]')) return;

    const url = meta.dataset.url;
    const EVERY = 10000;
    const IDLE = 8000;
    let current = Number(meta.content) || 0;
    let waiting = false;  // changed, but the page is busy
    let lastTouch = Date.now();
    let dirty = false;
    let asking = false;

    // ---- our own saves carry the new number ----------------------------
    const adopt = (value) => {
        const next = Number(value);
        // Ours alone moved it: the page already shows it. Anything else
        // moved it too: leave it, so the page still catches up.
        if (next && next - 1 === current) current = next;
    };
    const fetch0 = window.fetch.bind(window);
    window.fetch = async (...args) => {
        const response = await fetch0(...args);
        try { const v = response.headers.get('X-Live-Sync'); if (v) adopt(v); } catch { /* opaque response */ }
        return response;
    };
    const send0 = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.send = function (...args) {
        this.addEventListener('load', () => { try { const v = this.getResponseHeader('X-Live-Sync'); if (v) adopt(v); } catch { /* ignore */ } });
        return send0.apply(this, args);
    };

    // ---- is somebody in the middle of something? -----------------------
    const touch = () => { lastTouch = Date.now(); };
    ['pointerdown', 'keydown', 'wheel', 'touchstart', 'input'].forEach(e => window.addEventListener(e, touch, { capture: true, passive: true }));
    window.addEventListener('input', (e) => {
        if (e.target?.closest?.('form') && ! e.target.closest('[data-live-sync-ignore]')) dirty = true;
    }, true);
    window.addEventListener('submit', () => { dirty = false; }, true);

    const typing = () => {
        const a = document.activeElement;
        if (! a || a === document.body) return false;
        if (a.isContentEditable) return true;
        if (a.matches('textarea, select')) return true;
        return a.matches('input') && ! ['checkbox', 'radio', 'button', 'submit', 'reset', 'hidden'].includes((a.type || '').toLowerCase());
    };
    const shown = (el) => el.getClientRects().length > 0;
    const dialogOpen = () => {
        if (document.querySelector('dialog[open], [data-live-sync-busy]')) return true;
        return [...document.querySelectorAll('[role="dialog"], [aria-modal="true"]')]
            .some(el => el.id !== 'app-sidebar' && shown(el));
    };
    const busy = () => typing() || dirty || dialogOpen() || Date.now() - lastTouch < IDLE;

    // ---- the bar --------------------------------------------------------
    let bar = null;
    const showBar = () => {
        if (bar) return;
        bar = document.createElement('div');
        bar.setAttribute('data-live-sync-bar', '');
        bar.setAttribute('role', 'status');
        bar.style.cssText = 'position:fixed;left:50%;bottom:18px;transform:translateX(-50%);z-index:9999;display:flex;gap:12px;align-items:center;'
            + 'background:#1e293b;color:#fff;border-radius:999px;padding:8px 8px 8px 16px;font:600 13px/1.2 system-ui,sans-serif;box-shadow:0 8px 24px rgba(0,0,0,.25)';
        bar.innerHTML = '<span>Updated on another device</span>';
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = 'Refresh';
        button.style.cssText = 'background:#fff;color:#1e293b;border-radius:999px;padding:6px 14px;font:inherit;cursor:pointer;border:0';
        button.addEventListener('click', () => window.location.reload());
        bar.appendChild(button);
        document.body.appendChild(bar);
    };
    const hideBar = () => { bar?.remove(); bar = null; };

    // ---- drawing parts of the page again, in place ------------------------
    // Fetches this page afresh and swaps each data-live-sync-swap part for its
    // new copy. A part somebody is typing in is left alone until next time.
    // Only the parts on screen are asked for (X-Live-Sync-Parts), so a page
    // can skip building what is hidden — Staff attendance's History grid
    // while Live is showing (QA, 16 Dec 2026). A hidden part is marked stale
    // and drawn again by swapStale() when its page shows it.
    const onScreen = (el) => {
        for (let e = el; e && e.nodeType === 1; e = e.parentElement) {
            if (e.hidden || getComputedStyle(e).display === 'none') return false;
        }
        return true;
    };
    const swap = async (only = null) => {
        const all = [...document.querySelectorAll('[data-live-sync-swap]')];
        if (! all.length) return false;
        const parts = only ? all.filter(p => only.includes(p.getAttribute('data-live-sync-swap'))) : all.filter(onScreen);
        all.filter(p => ! parts.includes(p)).forEach(p => p.setAttribute('data-live-sync-stale', ''));
        if (! parts.length) return true;
        const names = parts.map(p => p.getAttribute('data-live-sync-swap'));
        const response = await fetch0(window.location.href, { headers: { Accept: 'text/html', 'X-Live-Sync-Parts': names.join(',') }, credentials: 'same-origin', cache: 'no-store' });
        if (! response.ok || response.redirected) throw new Error('No fresh copy of the page');
        const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
        let swapped = 0;
        parts.forEach((part) => {
            if (part.contains(document.activeElement) && typing()) return;
            const name = part.getAttribute('data-live-sync-swap');
            const next = [...fresh.querySelectorAll('[data-live-sync-swap]')].find(el => el.getAttribute('data-live-sync-swap') === name);
            if (! next) return;
            part.replaceWith(document.importNode(next, true));
            swapped++;
        });
        if (! swapped) throw new Error('Nothing on the fresh page to swap in');
        return true;
    };

    // ---- catching up ----------------------------------------------------
    const catchUp = async (next) => {
        if (typeof window.liveSyncRefresh === 'function') {
            try { await window.liveSyncRefresh(); current = next; waiting = false; hideBar(); return; } catch { /* fall back to a redraw */ }
        }
        if (document.querySelector('[data-live-sync-swap]')) {
            try { await swap(); current = next; waiting = false; hideBar(); return; } catch { /* fall back to a redraw */ }
        }
        if (busy()) { waiting = true; showBar(); return; }
        window.location.reload();
    };

    const ask = async () => {
        if (asking || document.hidden || ! navigator.onLine) return;
        asking = true;
        try {
            const response = await fetch0(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
            if (! response.ok) return;
            const { v } = await response.json();
            if (Number(v) !== current) await catchUp(Number(v));
        } catch { /* offline for a moment: next round */ } finally { asking = false; }
    };

    setInterval(ask, EVERY);
    // Waiting on a busy page: redraw as soon as it is left alone.
    setInterval(() => { if (waiting && ! busy() && ! document.hidden) window.location.reload(); }, 2000);
    document.addEventListener('visibilitychange', () => { if (! document.hidden) ask(); });
    window.addEventListener('online', ask);

    const swapStale = () => {
        const stale = [...document.querySelectorAll('[data-live-sync-swap][data-live-sync-stale]')].map(p => p.getAttribute('data-live-sync-swap'));
        return stale.length ? swap(stale).catch(() => false) : Promise.resolve(false);
    };

    window.liveSync = { ask, swap, swapStale, get version() { return current; }, busy };
})();
