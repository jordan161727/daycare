{{--
    The Add child draft on this device (QA, 16 Dec 2026).

    Saved to localStorage a moment after each change, as [name, value] pairs
    of the text answers only. Left out: the photo and every other file, the
    CSRF token, the send-once key, the import token and other hidden keys —
    a hidden date picker's value is the one hidden field kept, since it is
    the date typed. Wrapped in try/catch like 'attendance.view': private
    browsing or a full store just means no draft, never a broken form.

    Offered back when the page opens again ("Restore your unsaved draft?"),
    unless the form came back from the server with its answers already in it.
    Cleared on Discard, and once the child is saved (the success page says so
    with a one-time flag — see layouts.app).
--}}
<script>
    (() => {
        const form = document.querySelector('form[data-child-draft]');
        if (! form) return;
        const KEY = form.dataset.childDraft;
        const WEEK = 7 * 24 * 60 * 60 * 1000;
        const SKIP = /^(_token|_idem|_method|import_token|confirm_duplicate|confirm_hours|photo)$/;
        const offer = document.querySelector('[data-draft-offer]');

        const read = () => { try { const d = JSON.parse(localStorage.getItem(KEY) || 'null'); return d && Array.isArray(d.pairs) && Date.now() - d.at < WEEK ? d : null; } catch { return null; } };
        const drop = () => { try { localStorage.removeItem(KEY); } catch { /* nothing kept */ } };

        const isDate = (el) => !! el._flatpickr;
        const kept = (el) => el.name && ! SKIP.test(el.name) && ! el.disabled && el.type !== 'file' && el.type !== 'password'
            && el.type !== 'submit' && el.type !== 'button' && (el.type !== 'hidden' || isDate(el));

        const pairs = () => {
            const out = [];
            for (const el of form.elements) {
                if (! kept(el)) continue;
                if ((el.type === 'checkbox' || el.type === 'radio') && ! el.checked) continue;
                out.push([el.name, el.value]);
            }
            return out;
        };

        let typedSince = false;
        let timer = null;
        let cancelled = false;
        const save = () => {
            if (cancelled) return;
            const now = pairs();
            if (! now.some(([, v]) => String(v).trim() !== '')) return;
            try { localStorage.setItem(KEY, JSON.stringify({ at: Date.now(), pairs: now })); } catch { /* full or private: no draft */ }
        };
        const later = () => { typedSince = true; clearTimeout(timer); timer = setTimeout(save, 400); };

        const fire = (el) => { el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true })); };
        const restore = (draft) => {
            const byName = new Map();
            draft.pairs.forEach(([k, v]) => { if (! byName.has(k)) byName.set(k, []); byName.get(k).push(v); });
            for (const el of form.elements) {
                if (! kept(el) || ! byName.has(el.name)) continue;
                const values = byName.get(el.name);
                if (el.type === 'checkbox' || el.type === 'radio') {
                    const on = values.includes(el.value);
                    if (el.checked !== on) { el.checked = on; fire(el); }
                } else if (isDate(el)) {
                    el._flatpickr.setDate(values[0] || null, true);
                } else if (el.value !== values[0]) {
                    el.value = values[0] ?? '';
                    fire(el);
                }
            }
        };

        const hide = () => { if (offer) { offer.hidden = true; offer.style.display = 'none'; } };
        const start = () => {
            const draft = read();
            const sentBack = form.dataset.draftSentBack === '1';
            if (draft && ! sentBack && offer && JSON.stringify(draft.pairs) !== JSON.stringify(pairs())) {
                const when = new Date(draft.at);
                offer.querySelector('[data-draft-text]').textContent = 'Restore your unsaved draft from ' + when.toLocaleString([], { weekday: 'short', hour: 'numeric', minute: '2-digit' }) + '?';
                offer.hidden = false;
                offer.style.display = 'flex';
                offer.querySelector('[data-draft-restore]').addEventListener('click', () => { hide(); restore(draft); save(); });
                offer.querySelector('[data-draft-discard]').addEventListener('click', () => { hide(); drop(); });
            }
            form.addEventListener('input', later);
            form.addEventListener('change', later);
            // iPhone and iPad never send beforeunload, and may freeze or drop a
            // page the moment it is hidden — switching app, locking the iPad,
            // closing the tab. Keep what was typed then, not 400 ms later (QA B-22).
            const flush = () => { if (typedSince && ! cancelled) { clearTimeout(timer); save(); } };
            window.addEventListener('pagehide', flush);
            document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') flush(); });
        };

        // Cancel is the director saying "throw this away" (QA round 5,
        // B-29): the draft goes with it, and a save still waiting on its
        // 400 ms cannot put it back on the way out. Capture phase, so it
        // runs before anything else hears the click. "Leave anyway" is not
        // Cancel: it keeps the draft (B-23).
        document.addEventListener('click', (e) => {
            if (! e.target.closest?.('[data-cancel-form]')) return;
            cancelled = true;
            clearTimeout(timer);
            drop();
        }, true);

        // After Alpine and the date pickers have drawn the form.
        if (document.readyState === 'complete') setTimeout(start, 50); else window.addEventListener('load', () => setTimeout(start, 50));
        window.childDraft = { read, drop, save, restore, pairs, get typedSince() { return typedSince; } };
    })();
</script>
