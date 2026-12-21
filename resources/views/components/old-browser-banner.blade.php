{{--
    "This browser is too old" — on the screens that run on iPads at the desk
    and in the rooms: /clock, /room, /kiosk, /staff/kiosk, /check-in, /login.

    The floor is Safari / iPadOS 15.4 (QA B-21, Dec 2026; docs/browser-support.md):
    the first Safari with cascade layers (@layer), which all of Tailwind v4's
    CSS sits in. Below it the page cannot be styled at all; from 15.4 the
    build's fallbacks (vite-plugins/legacy-safari.js) draw it properly. So the
    banner shows only where cascade layers are missing — iPadOS 15.0–15.3,
    Chrome before 99, Firefox before 97 — and not on 15.4–16.3, which work.

    Plain hex, inline, and ES5 on purpose: it has to draw on exactly the
    browsers that cannot draw the rest of the page.
--}}
<div id="old-browser-banner" data-old-browser-banner role="alert" hidden
     style="position: relative; z-index: 10000; margin: 0; padding: 12px 16px; background: #fff4e5; border-bottom: 2px solid #f0a64a; color: #7a3d00; font: 600 15px/1.4 -apple-system, system-ui, 'Segoe UI', sans-serif; text-align: center;">
    This browser is too old for AngelNest — colours and buttons will not show properly.
    Please update to iPadOS / iOS 15.4 or later, Chrome 99+, Firefox 97+ or Safari 15.4+.
</div>
<script>
(function () {
    // Cascade layers: CSSLayerBlockRule exists exactly where @layer is understood.
    var ok = false;
    try { ok = typeof window.CSSLayerBlockRule !== 'undefined'; } catch (e) { ok = false; }
    if (! ok) {
        var b = document.getElementById('old-browser-banner');
        if (b) b.removeAttribute('hidden');
    }
})();
</script>
