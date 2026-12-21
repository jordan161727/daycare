/*
 * "You have unsaved changes — leave anyway?" that works on iPhone and iPad
 * (QA, 16 Dec 2026).
 *
 * The pages already warn with beforeunload, which desktop browsers show and
 * iOS Safari never does. So while a page says it holds unsaved changes, this
 * catches the two ways out that stay inside the app and asks first, in its
 * own dialog:
 *
 *   - a click on a link to another page of the app (sidebar, breadcrumbs,
 *     Cancel-less links on the page);
 *   - the Back button / back swipe: one extra history entry is pushed the
 *     first time the page is dirty, and going back past it asks.
 *
 *   - a form marked data-leave-ask (the menu's Sign out): asks before it goes;
 *   - a page's own script that moves on (window.leaveGuard.go(url) instead of
 *     setting location.href — "Message parents" on the child record).
 *
 * None of these lean on beforeunload, which iOS Safari ignores (QA B-22).
 * A page put back from the back-forward cache starts guarding again.
 *
 * A page signs up with window.leaveGuard.add(() => isDirty, release). Links
 * marked data-cancel-form or data-leave-ok are choices to leave and never held.
 *
 * "Leave anyway" is final (QA B-23, 16 Dec 2026): it runs every page's
 * release (clear its dirty flag, keep its draft), stops holding links, Back
 * and beforeunload, and only then goes — the browser's own "Leave site?"
 * never follows the app's dialog, and nothing is left to keep the page.
 *
 * Inlined into the page (like live-sync.js), so it needs no asset build.
 */
(() => {
    if (window.leaveGuard) return;

    const checks = [];
    const releases = [];
    let leaving = false;
    let pushed = false;
    let dialog = null;

    const dirty = () => ! leaving && checks.some((fn) => { try { return !! fn(); } catch { return false; } });

    const close = () => { dialog?.remove(); dialog = null; };

    // Let go of the page for good, then go.
    const leave = (go) => {
        leaving = true;
        releases.forEach((fn) => { try { fn(); } catch { /* a page's own tidy-up never keeps it */ } });
        // A tick later: history.back() called inside the dialog click was dropped by Chrome.
        setTimeout(go, 0);
    };

    const ask = (onLeave, onStay) => {
        close();
        dialog = document.createElement('div');
        dialog.setAttribute('data-leave-dialog', '');
        dialog.style.cssText = 'position:fixed;inset:0;z-index:10000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(15,23,42,.45)';
        dialog.innerHTML = '<div role="alertdialog" aria-modal="true" aria-labelledby="leave-guard-title" style="max-width:380px;width:100%;background:#fff;color:#1c2130;border-radius:16px;padding:20px;box-shadow:0 20px 50px rgba(0,0,0,.25);font:15px/1.45 system-ui,-apple-system,sans-serif">'
            + '<p id="leave-guard-title" style="margin:0 0 6px;font-weight:700;font-size:17px">You have unsaved changes</p>'
            + '<p style="margin:0 0 16px;color:#5b6274">Leave anyway? What you typed on this page will be lost.</p>'
            + '<div style="display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap">'
            + '<button type="button" data-leave-stay style="min-height:44px;padding:0 16px;border-radius:10px;border:1px solid #cfd3de;background:#fff;color:#1c2130;font:inherit;font-weight:600;cursor:pointer">Stay on this page</button>'
            + '<button type="button" data-leave-go style="min-height:44px;padding:0 16px;border-radius:10px;border:0;background:#be123c;color:#fff;font:inherit;font-weight:600;cursor:pointer">Leave anyway</button>'
            + '</div></div>';
        dialog.querySelector('[data-leave-stay]').addEventListener('click', () => { close(); onStay?.(); });
        dialog.querySelector('[data-leave-go]').addEventListener('click', () => { close(); leave(onLeave); });
        dialog.addEventListener('keydown', (e) => { if (e.key === 'Escape') { close(); onStay?.(); } });
        document.body.appendChild(dialog);
        dialog.querySelector('[data-leave-stay]').focus();
    };

    // ---- links ------------------------------------------------------------
    document.addEventListener('click', (e) => {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest?.('a[href]');
        if (! a || a.closest('[data-cancel-form], [data-leave-ok]')) return;
        if (a.target && a.target !== '_self') return;
        if (a.hasAttribute('download')) return;
        let url;
        try { url = new URL(a.href, location.href); } catch { return; }
        if (url.origin !== location.origin) return;
        // A jump within this page is not leaving it.
        if (url.pathname === location.pathname && url.search === location.search && url.hash) return;
        if (! dirty()) return;
        e.preventDefault();
        e.stopPropagation();
        ask(() => { location.href = url.href; });
    }, true);

    // ---- Back ---------------------------------------------------------------
    const arm = () => {
        // Not while the dialog is up (its focus move fires change on the box
        // just left) nor once leaving: a fresh entry then would swallow Back.
        if (pushed || dialog || leaving || ! dirty()) return;
        try { history.pushState({ leaveGuard: true }, '', location.href); pushed = true; } catch { /* no history API */ }
    };
    ['input', 'change'].forEach((t) => document.addEventListener(t, () => setTimeout(arm, 0), true));

    window.addEventListener('popstate', () => {
        if (! pushed) return;
        pushed = false;
        if (leaving) return;
        if (! dirty()) { history.back(); return; }
        ask(() => history.back(), () => arm());
    });

    // Once leaving, no page's beforeunload asks again (window capture runs first).
    window.addEventListener('beforeunload', (e) => { if (leaving) e.stopImmediatePropagation(); }, true);

    // The menu's Sign out (and any form marked data-leave-ask) is a way out, not a save: ask first.
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (! form?.matches?.('[data-leave-ask]') || ! dirty()) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        ask(() => HTMLFormElement.prototype.submit.call(form));
    }, true);

    // A save on its way out is not leaving with unsaved changes.
    document.addEventListener('submit', (e) => { if (! e.defaultPrevented) setTimeout(() => { if (! e.defaultPrevented) leaving = true; }, 0); });

    // iOS puts a page back from its back-forward cache as it was left: with
    // "leaving" set. Guard it again from the next keystroke.
    window.addEventListener('pageshow', (e) => { if (e.persisted) { leaving = false; pushed = false; } });

    window.leaveGuard = {
        add(fn, release) { checks.push(fn); if (release) releases.push(release); },
        isDirty: dirty,
        isLeaving: () => leaving,
        // Cancel and other deliberate ways out: let go without asking.
        release: () => { leaving = true; releases.forEach((fn) => { try { fn(); } catch { /* ignore */ } }); },
        arm,
        // A page's script moving on: asks first while there are unsaved changes.
        go(url) { if (dirty()) ask(() => { location.href = url; }); else location.href = url; },
    };
})();
