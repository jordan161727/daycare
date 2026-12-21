@extends('layouts.app')
@section('title', 'Family app')
@section('own-flash', '1')
@section('content')
{{-- The Family app page (25 Nov 2026, with invite codes — "Option C"):
     every child needs one grown-up on the AngelNest app. A text invite needs
     a cell number; an invite code doesn't — the office shares it by message,
     in person or on a printed slip. Rows come from ParentAppRoster and are
     drawn by parent-app/_row; the chips, rooms and search filter them here.
     A row's buttons ask ParentAppPageController / InvitationController for
     JSON and redraw just that row. Director only. --}}
<x-kids-background />

@php
    $roomLabel = fn (string $r) => $r === 'PreK' ? 'Pre-K' : $r;
    $all = collect($lite);
    $real = $all->reject(fn ($r) => $r['test']);
    $n = fn (string ...$t) => $all->whereIn('task', $t)->count();
    $total = $all->count();
@endphp

<style>
    .fa { --ink: #1d2140; --muted: #555b74; --line: #e4e6f0; --line-strong: #d5d8e6; --card: #fff; --sunken: #f5f6fb; --sel: #f5f7ff;
        --accent: #2563eb; --accent-soft: #e6eeff; --accent-ink: #1d4ed8; --ok: #146c3e; --ok-soft: #e3f4ea; --warn: #7a4a00; --warn-soft: #fff1d6; --warn-dot: #e59a0b;
        --bad: #a3241a; --bad-soft: #fde7e5; --peri: #5a63c9;
        position: relative; display: flex; flex-direction: column; gap: 16px; color: var(--ink); font-family: Inter, system-ui, sans-serif; font-size: 15px; line-height: 22px; }
    .dark .fa { --ink: #e2e8f0; --muted: #a3adc8; --line: rgb(255 255 255 / .1); --line-strong: rgb(255 255 255 / .2); --card: rgb(15 23 42); --sunken: rgb(30 41 59 / .7); --sel: rgb(37 99 235 / .12);
        --accent: #6f9bff; --accent-soft: rgb(37 99 235 / .25); --accent-ink: #a9c2ff; --ok: #6ee7a0; --ok-soft: rgb(20 108 62 / .3); --warn: #fbbf5a; --warn-soft: rgb(122 74 0 / .35); --bad: #fda4a0; --bad-soft: rgb(163 36 26 / .3); }
    .fa a { color: var(--accent-ink); text-decoration: none; } .fa a:hover { text-decoration: underline; }
    .fa :is(button, a, input):focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
    .fa-card { background: var(--card); border: 1px solid var(--line); border-radius: 20px; box-shadow: 0 1px 2px rgb(29 33 64 / .04), 0 8px 24px -18px rgb(29 33 64 / .14); }
    .fa-caps { margin: 0; font-size: 12px; line-height: 16px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); }
    .fa-small { font-size: 13px; line-height: 18px; }
    .fa-muted { color: var(--muted); }
    .fa-mono, .fa-code { font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
    .fa-mono { font-size: 13px; }

    .fa-head { padding: 24px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px; }
    .fa-head h1 { margin: 4px 0; font-size: 26px; line-height: 32px; font-weight: 700; }
    .fa-head p.fa-lede { margin: 0; max-width: 620px; color: var(--muted); }
    .fa-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    .fa-tick { display: inline-flex; align-items: center; gap: 8px; min-height: 44px; font-size: 14px; font-weight: 600; cursor: pointer; }
    .fa-tick input, .fa-check input { width: 18px; height: 18px; accent-color: var(--accent); cursor: pointer; }

    .fa-btn { font: inherit; display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 44px; padding: 0 20px; border: 1px solid var(--line-strong); border-radius: 999px; background: var(--card); color: var(--ink) !important; font-size: 14px; font-weight: 600; cursor: pointer; white-space: nowrap; text-decoration: none !important; }
    .fa-btn:hover { border-color: var(--accent); }
    .fa-btn-pri { border-color: var(--accent); background: var(--accent); color: #fff !important; }
    .fa-btn-pri:hover { background: #1d4fd0; }
    .dark .fa-btn-pri { color: #0f172a !important; }
    .fa-btn-sm { min-height: 40px; padding: 0 16px; font-size: 13px; }
    .fa-btn:disabled { cursor: default; background: var(--sunken); border-color: var(--line); color: var(--muted) !important; }
    .fa-btn-danger { border-color: transparent; background: var(--bad-soft); color: var(--bad) !important; }
    .fa-btn-danger:hover { border-color: var(--bad); }
    .fa-btn-warn { border-color: #f0c27a; background: var(--card); color: var(--warn) !important; }
    .fa-link { font: inherit; background: none; border: 0; padding: 0; min-height: 40px; display: inline-flex; align-items: center; color: var(--accent-ink) !important; font-weight: 600; cursor: pointer; white-space: nowrap; }
    .fa-link:hover { text-decoration: underline; }
    .fa-link:disabled { color: var(--muted) !important; cursor: wait; }

    .fa-flash { padding: 12px 16px; border-radius: 12px; font-weight: 600; font-size: 14px; }
    .fa-flash.ok { background: var(--ok-soft); color: var(--ok); } .fa-flash.bad { background: var(--warn-soft); color: var(--warn); }

    .fa-stats { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; }
    .fa-stat { padding: 16px 20px; display: flex; flex-direction: column; gap: 2px; }
    .fa-stat b { font-size: 28px; line-height: 36px; font-variant-numeric: tabular-nums; }
    .fa-stat.acc { background: var(--accent-soft); border-color: transparent; }
    .fa-stat.acc .fa-caps, .fa-stat.acc b { color: var(--accent-ink); }

    .fa-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .fa-chipbtn { font: inherit; display: inline-flex; align-items: center; gap: 8px; min-height: 40px; padding: 0 16px; border-radius: 999px; border: 1px solid var(--line-strong); background: var(--card); color: var(--ink); font-size: 14px; font-weight: 600; cursor: pointer; white-space: nowrap; }
    .fa-chipbtn:hover { border-color: var(--accent); }
    .fa-chipbtn[aria-pressed="true"] { background: var(--accent-soft); border-color: var(--accent); color: var(--accent-ink); }
    .fa-chipbtn .n { min-width: 22px; padding: 0 7px; border-radius: 999px; background: var(--sunken); font-size: 12px; line-height: 20px; text-align: center; font-variant-numeric: tabular-nums; }
    .fa-chipbtn[aria-pressed="true"] .n { background: var(--card); }

    .fa-notice { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 16px; border-radius: 12px; background: var(--warn-soft); border: 1px solid #f6d79a; color: var(--ink); }
    .dark .fa-notice { border-color: rgb(245 158 11 / .35); }
    .fa-notice p { margin: 0; display: flex; gap: 10px; align-items: flex-start; }
    .fa-notice svg { flex: none; color: var(--warn); margin-top: 2px; }

    .fa-filters { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
    .fa-rooms { display: flex; flex-wrap: wrap; gap: 8px; }
    .fa-room { font: inherit; font-size: 13px; font-weight: 600; min-height: 40px; padding: 0 16px; border-radius: 999px; border: 1px solid var(--line-strong); background: var(--card); color: var(--ink); cursor: pointer; white-space: nowrap; }
    .fa-room[aria-pressed="true"] { background: var(--ink); border-color: var(--ink); color: var(--card); }
    .fa-search { position: relative; flex: 0 1 300px; min-width: 220px; }
    .fa-search svg { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: var(--muted); pointer-events: none; }
    .fa-search input { font: inherit; font-size: 14px; width: 100%; height: 44px; box-sizing: border-box; padding: 0 16px 0 40px; border-radius: 999px; border: 1px solid var(--line-strong); background: var(--card); color: var(--ink); }
    .fa-search input::placeholder { color: #767b8a; }

    .fa-bulk { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 16px; border-bottom: 1px solid var(--line); background: var(--sunken); }
    .fa-bulk p { margin: 0; font-size: 14px; font-weight: 600; }
    .fa-list { overflow: hidden; }
    .fa-scroll { overflow-x: auto; }
    .fa-tbl { width: 100%; min-width: 1000px; border-collapse: collapse; }
    .fa-tbl th { font-size: 12px; line-height: 16px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); text-align: left; padding: 12px 16px; border-bottom: 1px solid var(--line); white-space: nowrap; }
    .fa-tbl td { padding: 12px 16px; border-bottom: 1px solid var(--line); vertical-align: middle; font-size: 14px; line-height: 20px; }
    .fa-tbl tr.fa-sel td { background: var(--sel); }
    .fa-tbl tr.fa-group td { background: var(--sunken); padding: 8px 16px; font-size: 13px; font-weight: 600; color: var(--ink); }
    .fa-tbl tr.fa-group td span { color: var(--muted); font-weight: 500; }
    .fa-tbl .fa-check { width: 1%; padding-right: 0; }
    .fa-wrap { min-width: 160px; }
    .fa-cell { min-width: 140px; }
    .fa-issue { color: var(--warn); font-weight: 600; margin-top: 2px; }
    .fa-next { width: 1%; }
    .fa-step { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 14px; }
    .fa-hint { margin-top: 4px; }
    .fa-who { display: flex; align-items: center; gap: 12px; min-width: 200px; }
    .fa-av { width: 36px; height: 36px; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 700; flex: none; }
    .fa-name { font-weight: 600; }
    .fa-person { color: var(--ink) !important; font-weight: 600; }
    .fa-tag { display: inline-flex; margin-left: 6px; padding: 0 8px; border-radius: 999px; background: var(--sunken); color: var(--muted); font-size: 12px; font-weight: 600; line-height: 20px; }
    .fa-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 11px; border-radius: 999px; font-size: 13px; font-weight: 600; line-height: 20px; white-space: nowrap; }
    .fa-dot { width: 7px; height: 7px; border-radius: 999px; background: currentColor; }
    .fa-ok { background: var(--ok-soft); color: var(--ok); }
    .fa-acc { background: var(--accent-soft); color: var(--accent-ink); }
    .fa-warn { background: var(--warn-soft); color: var(--warn); } .fa-warn .fa-dot { background: var(--warn-dot); }
    .fa-bad { background: var(--bad-soft); color: var(--bad); }
    .fa-mut { background: var(--sunken); color: var(--muted); }
    .fa-picks { display: flex; flex-wrap: wrap; gap: 8px; min-width: 260px; margin-top: 8px; }
    .fa-pick { font: inherit; font-size: 13px; font-weight: 600; min-height: 40px; padding: 0 14px; border-radius: 999px; border: 1px solid #f0c27a; background: var(--card); color: var(--ink); cursor: pointer; white-space: nowrap; }
    .fa-pick:hover { background: var(--warn-soft); }
    .fa-pick:disabled { opacity: .6; cursor: wait; }
    .fa-empty { padding: 32px 16px; text-align: center; }
    .fa-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); z-index: 80; max-width: calc(100vw - 32px); padding: 12px 20px; border-radius: 999px; background: #1d2140; color: #fff; font-size: 14px; font-weight: 600; box-shadow: 0 10px 28px rgb(29 33 64 / .25); }
    .fa-toast.bad { background: #a3241a; }

    /* The invite code modal. */
    .fa-veil { position: fixed; inset: 0; z-index: 70; background: rgb(29 33 64 / .45); display: flex; align-items: center; justify-content: center; padding: 16px; }
    .fa-modal { width: 640px; max-width: 100%; max-height: calc(100vh - 32px); overflow-y: auto; background: var(--card); border-radius: 20px; box-shadow: 0 24px 60px -20px rgb(29 33 64 / .45); }
    .fa-modal-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; padding: 24px 24px 16px; }
    .fa-modal-head h2 { margin: 2px 0; font-size: 20px; line-height: 28px; font-weight: 700; }
    .fa-x { flex: none; width: 44px; height: 44px; border-radius: 999px; border: 1px solid var(--line-strong); background: var(--card); color: var(--ink); font-size: 22px; line-height: 1; cursor: pointer; }
    .fa-x:hover { border-color: var(--accent); }
    .fa-modal-body { padding: 0 24px 20px; display: flex; flex-direction: column; gap: 16px; }
    .fa-well { background: var(--sunken); border-radius: 16px; padding: 16px; display: flex; gap: 20px; align-items: center; }
    .fa-well img { width: 148px; height: 148px; flex: none; background: #fff; border-radius: 12px; padding: 6px; }
    .fa-code { font-size: 44px; line-height: 52px; font-weight: 700; letter-spacing: .12em; color: var(--ink); word-break: break-all; }
    .fa-linktext { font-family: 'JetBrains Mono', ui-monospace, monospace; font-size: 13px; color: var(--accent-ink); word-break: break-all; }
    .fa-msg { border: 1px solid var(--line); border-radius: 12px; padding: 12px 14px; font-size: 14px; line-height: 21px; overflow-wrap: anywhere; }
    .fa-grid3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
    .fa-modal-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 16px 24px 24px; border-top: 1px solid var(--line); }
    .fa-modal-foot p { margin: 0; max-width: 300px; }

    @media (max-width: 1023px) { .fa-stats { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    @media (max-width: 639px) {
        .fa-head { padding: 16px; }
        .fa-head .fa-actions, .fa-head .fa-actions form, .fa-head .fa-actions .fa-btn { width: 100%; }
        .fa-search { flex-basis: 100%; }
        .fa-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .fa-well { flex-direction: column; align-items: flex-start; }
        .fa-code { font-size: 34px; line-height: 42px; }
        .fa-grid3 { grid-template-columns: 1fr 1fr; }
    }
</style>

<script>
    window.familyApp = (cfg) => ({
        rows: cfg.rows, task: cfg.task, room: cfg.room, q: cfg.q, waiting: cfg.waiting,
        busy: {}, bulkBusy: false, invitingAll: false, stay: [], picked: [], withCodes: false, toast: '', toastBad: false, toastTimer: null,
        modal: null, modalLan: null, copied: '', canShare: typeof navigator.share === 'function',
        init() {
            if (this.room !== 'all' && ! Object.values(this.rows).some(r => r.room === this.room)) this.room = 'all';
            this.$watch('q', () => { this.stay = []; this.sync(); });
        },
        list() { return Object.values(this.rows); },
        count(...tasks) { return tasks[0] === 'all' ? this.list().length : this.list().filter(r => tasks.includes(r.task)).length; },
        real(...tasks) { return this.list().filter(r => ! r.test && (tasks.length === 0 || tasks.includes(r.task))).length; },
        match(lan, r) {
            if (this.stay.includes(lan)) return true;
            if (this.task !== 'all' && r.task !== this.task) return false;
            if (this.room !== 'all' && r.room !== this.room) return false;
            const q = this.q.trim().toLowerCase();
            return q === '' || r.search.includes(q);
        },
        show(lan) { const r = this.rows[lan]; return !! r && this.match(lan, r); },
        inGroup(room) { return Object.entries(this.rows).filter(([lan, r]) => r.room === room && this.match(lan, r)).length; },
        shown() { return Object.entries(this.rows).filter(([lan, r]) => this.match(lan, r)).length; },
        setTask(t) { this.task = t; this.stay = []; this.sync(); },
        setRoom(r) { this.room = r; this.stay = []; this.sync(); },
        sync() {
            const u = new URL(window.location.href);
            [['task', this.task, 'all'], ['room', this.room, 'all'], ['q', this.q.trim(), '']].forEach(([k, v, none]) => v === none ? u.searchParams.delete(k) : u.searchParams.set(k, v));
            window.history.replaceState(null, '', u);
        },

        // Picking rows for codes in bulk.
        toggle(lan) { this.picked = this.picked.includes(lan) ? this.picked.filter(l => l !== lan) : [...this.picked, lan]; },
        selectable() { return Object.entries(this.rows).filter(([lan, r]) => r.pick && this.match(lan, r)).map(([lan]) => lan); },
        allPicked() { const s = this.selectable(); return s.length > 0 && s.every(l => this.picked.includes(l)); },
        toggleAll() { const s = this.selectable(); this.picked = this.allPicked() ? this.picked.filter(l => ! s.includes(l)) : [...new Set([...this.picked, ...s])]; },
        pickedCodes() { return this.picked.map(l => this.rows[l]?.codeId).filter(Boolean); },
        flyerUrl() {
            if (! this.withCodes) return cfg.urls.flyer;
            return cfg.urls.flyer + '?codes=' + (this.picked.length ? this.pickedCodes().join(',') : 'all');
        },
        printPicked() {
            const ids = this.pickedCodes();
            if (ids.length === 0) { this.say('None of the selected families has a code yet — generate codes first.', true); return; }
            window.open(cfg.urls.printBulk + '?ids=' + ids.join(','), '_blank', 'noopener');
        },

        say(text, bad = false) {
            this.toast = text; this.toastBad = bad;
            clearTimeout(this.toastTimer);
            this.toastTimer = setTimeout(() => { this.toast = ''; }, 4000);
        },
        // A row's answer: draw it again, move the numbers on.
        apply(lan, data) {
            if (! this.stay.includes(lan)) this.stay.push(lan);
            if (data.row) this.rows[lan] = data.row; else delete this.rows[lan];
            const tr = this.$root.querySelector('tr[data-row="' + CSS.escape(lan) + '"]');
            if (tr) { if (data.html) tr.outerHTML = data.html; else tr.remove(); }
            if (data.row && ! data.row.pick) this.picked = this.picked.filter(l => l !== lan);
        },
        totals(data) {
            if (data.waiting !== undefined) this.waiting = data.waiting;
            const badge = document.querySelector('[data-needs-fix]');
            if (badge && data.needsFix !== undefined) { badge.textContent = data.needsFix; badge.style.display = data.needsFix > 0 ? '' : 'none'; }
        },
        sendKeys: {},
        async send(url, method, body, lan) {
            if (lan && this.busy[lan]) return null;
            if (lan) this.busy = { ...this.busy, [lan]: true };
            try {
                const opts = { method, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': cfg.csrf } };
                // A one-time key per thing being sent — this code, this child's
                // invites — kept until it goes through, so a double press or a
                // retry is the same send (B-06, see SendOnce).
                const keyed = method === 'POST' && ! (body instanceof FormData);
                const sendKey = keyed ? url + '|' + JSON.stringify(body || {}) : null;
                if (keyed) { this.sendKeys[sendKey] ??= window.sendKey(); body = { ...(body || {}), _idem: this.sendKeys[sendKey] }; }
                if (body instanceof FormData) opts.body = body;
                else if (body) { opts.body = JSON.stringify(body); opts.headers['Content-Type'] = 'application/json'; }
                const res = await fetch(url, opts);
                const data = await res.json().catch(() => ({}));
                if (res.ok && keyed) delete this.sendKeys[sendKey];
                if (! res.ok) {
                    this.say(res.status === 419 ? 'This page has been open a while — reload it and try again.' : (data.message || 'That didn’t go through — try again.'), true);
                    return null;
                }
                return data;
            } catch (e) {
                this.say('No connection — try again.', true);
                return null;
            } finally {
                if (lan) { const b = { ...this.busy }; delete b[lan]; this.busy = b; }
            }
        },
        async act(form, lan) {
            const data = await this.send(form.action, 'POST', new FormData(form), lan);
            if (! data) return;
            this.apply(data.lan || lan, data); this.totals(data); this.say(data.message);
        },
        async code(childId, personId, lan) {
            const data = await this.send(cfg.urls.store, 'POST', { child_id: childId, person_id: personId }, lan);
            if (! data) return;
            this.apply(data.lan || lan, data); this.totals(data); this.open(data.invite, data.lan || lan);
        },
        async showCode(id, lan) {
            const data = await this.send(cfg.urls.show.replace('__ID__', id), 'GET', null, lan);
            if (data) this.open(data.invite, lan);
        },
        async regen(id, lan) {
            if (this.modal && ! confirm('Make a new code? The old one stops working right away.')) return;
            const data = await this.send(cfg.urls.regenerate.replace('__ID__', id), 'POST', {}, lan);
            if (! data) return;
            this.apply(data.lan || lan, data); this.totals(data); this.open(data.invite, data.lan || lan); this.say(data.message);
        },
        async revoke() {
            if (! confirm('Stop this code? It stops working right away. You can make a new one any time.')) return;
            const lan = this.modalLan;
            const data = await this.send(this.modal.urls.revoke, 'DELETE', {}, lan);
            if (! data) return;
            this.apply(lan, data); this.totals(data); this.close(); this.say(data.message);
        },
        async bulk() {
            if (this.bulkBusy) return;
            this.bulkBusy = true;
            try { await this.bulkSend(); } finally { this.bulkBusy = false; }
        },
        async bulkSend() {
            const ids = this.picked.map(l => this.rows[l]?.id).filter(Boolean);
            const data = await this.send(cfg.urls.bulk, 'POST', { child_ids: ids }, null);
            if (! data) return;
            (data.rows || []).forEach(r => this.apply(r.lan, r));
            this.totals(data); this.say(data.message, data.made === 0);
        },

        open(invite, lan) { this.modal = invite; this.modalLan = lan; this.copied = ''; setTimeout(() => document.querySelector('[data-code-modal] .fa-x')?.focus(), 50); },
        close() { this.modal = null; this.copied = ''; },
        async copy(what) {
            const text = { code: this.modal.code, link: this.modal.link, message: this.modal.message }[what];
            try { await navigator.clipboard.writeText(text); this.copied = what; setTimeout(() => { if (this.copied === what) this.copied = ''; }, 2000); }
            catch (e) { this.say('Couldn’t copy — select the text and copy it instead.', true); }
        },
        share() { navigator.share({ title: this.modal.title, text: this.modal.message }).catch(() => {}); },
    });
</script>

<div class="fa" x-data="familyApp(@js([
        'rows' => $lite, 'task' => $task, 'room' => $roomPick, 'q' => $search, 'waiting' => $waiting, 'csrf' => csrf_token(),
        'urls' => [
            'flyer' => route('parent-app.flyer'),
            'printBulk' => route('parent-app.invitations.print-bulk'),
            'store' => route('parent-app.invitations.store'),
            'bulk' => route('parent-app.invitations.bulk'),
            'show' => route('parent-app.invitations.show', ['invite' => '__ID__']),
            'regenerate' => route('parent-app.invitations.regenerate', ['invite' => '__ID__']),
        ],
    ]))" @keydown.escape.window="modal && close()" data-parent-app>

    <header class="fa-card fa-head">
        <div>
            <p class="fa-caps">Families</p>
            <h1>Family app</h1>
            <p class="fa-lede">Invite each child’s app grown-up. Text invites need a cell number. Invite codes don’t — share them by message, in person, or on a printed slip.</p>
        </div>
        <div class="fa-actions">
            <label class="fa-tick"><input type="checkbox" x-model="withCodes" data-with-codes> Include codes on flyer</label>
            <a href="{{ route('parent-app.flyer') }}" :href="flyerUrl()" target="_blank" rel="noopener" class="fa-btn" data-flyer>Print parent flyer</a>
            <form method="POST" action="{{ route('parent-app.invite-all') }}" @submit="if (invitingAll || ! confirm('Text an app invite to ' + waiting + (waiting === 1 ? ' grown-up' : ' grown-ups') + ' who are ready and haven’t been invited?')) $event.preventDefault(); else invitingAll = true">
                @csrf
                {{-- One key per page: pressed twice, or resent by the browser, it invites once (B-06). --}}
                <input type="hidden" name="_idem" value="{{ \Illuminate\Support\Str::uuid() }}" data-send-key>
                <button type="submit" class="fa-btn fa-btn-pri" data-invite-all @disabled($waiting === 0) :disabled="waiting === 0 || invitingAll" :aria-busy="invitingAll" :title="waiting === 0 ? 'Nobody is ready and waiting right now' : waiting + ' ready to invite'" x-text="invitingAll ? 'Sending invites…' : 'Invite all ready families'">Invite all ready families</button>
            </form>
        </div>
    </header>

    {{-- The flyer's scan codes need the store links (QA, Dec 2026): said here
         until both are set, so a flyer is not printed without them. --}}
    @php($missingStores = array_keys(array_filter(['App Store (PARENT_APP_STORE_URL)' => blank(config('daycare.parent_app.app_store_url')), 'Google Play (PARENT_APP_PLAY_URL)' => blank(config('daycare.parent_app.play_store_url'))])))
    @if($missingStores !== [])
        <div class="fa-card" style="padding: 14px 18px; border-color: #f3d38b; background: #fdf3dc; color: #7a4a00;" role="status" data-store-links-missing>
            <b>The printable flyer has no {{ count($missingStores) === 2 ? 'store codes' : 'code' }} for {{ implode(' or ', $missingStores) }} yet.</b>
            Add the store {{ count($missingStores) === 2 ? 'links' : 'link' }} to the server’s .env once the app is published, then print the flyer again.
        </div>
    @endif

    @if(session('success'))
        <div class="fa-flash ok" role="status" data-flash>{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="fa-flash bad" role="alert" data-flash-error>{{ session('error') }}</div>
    @endif

    {{-- Where the centre is. --}}
    <section class="fa-stats" aria-label="Summary" data-summary>
        <div class="fa-card fa-stat" data-stat="children">
            <p class="fa-caps">Children</p>
            <b x-text="real()">{{ $real->count() }}</b>
            {{-- What it counts (QA, 22 Dec 2026): not the Children page's Active number. --}}
            <span class="fa-small fa-muted" data-count-note>One per child: enrolled, starting soon, or withdrawn with an app parent. Duplicate records merged; Test Parent not counted</span>
        </div>
        <div class="fa-card fa-stat" data-stat="on">
            <p class="fa-caps">Joined</p>
            <b x-text="real('on')">{{ $real->where('task', 'on')->count() }}</b>
            <span class="fa-small fa-muted">On the app</span>
        </div>
        <div class="fa-card fa-stat" data-stat="text">
            <p class="fa-caps">Invited by text</p>
            <b x-text="count('nudge')">{{ $n('nudge') }}</b>
            <span class="fa-small fa-muted">Not joined yet</span>
        </div>
        <div class="fa-card fa-stat acc" data-stat="code">
            <p class="fa-caps">Invited by code</p>
            <b x-text="count('code', 'expired')">{{ $n('code', 'expired') }}</b>
            <span class="fa-small fa-muted" x-text="count('expired') ? count('expired') + (count('expired') === 1 ? ' code expired' : ' codes expired') : 'All codes current'">{{ $n('expired') ? $n('expired').($n('expired') === 1 ? ' code expired' : ' codes expired') : 'All codes current' }}</span>
        </div>
        <div class="fa-card fa-stat" data-stat="fix">
            <p class="fa-caps">Need a fix</p>
            <b x-text="count('choose', 'nocell', 'short', 'add')">{{ $n('choose', 'nocell', 'short', 'add') }}</b>
            <span class="fa-small fa-muted">Before anyone can join</span>
        </div>
    </section>
    @if($testOnApp > 0 || $n('other') > 0)
        <p class="fa-small fa-muted" style="margin: -8px 0 0;" data-other>
            @if($testOnApp > 0){{ $testOnApp === 1 ? 'The Test Parent account is' : $testOnApp.' Test Parent accounts are' }} on the app.@endif
            @if($n('other') > 0) {{ $n('other') }} more {{ $n('other') === 1 ? 'is' : 'are' }} restricted or withdrawn — the director decides those.@endif
        </p>
    @endif

    {{-- What needs doing: each chip filters the list. --}}
    <section aria-labelledby="fa-tasks-title" style="display: flex; flex-direction: column; gap: 8px;">
        <h2 id="fa-tasks-title" class="fa-caps">What needs doing</h2>
        <div class="fa-chips">
            @foreach($tasks as $key => $label)
                <button type="button" class="fa-chipbtn" data-task-card="{{ $key }}" :aria-pressed="task === @js($key) ? 'true' : 'false'" aria-pressed="{{ $task === $key ? 'true' : 'false' }}" @click="setTask(@js($key))"
                    @if($key !== 'all') x-show="count(@js($key)) > 0 || task === @js($key)" @if($n($key) === 0 && $task !== $key) style="display: none;" @endif @endif>
                    {{ $label }} <span class="n" x-text="count(@js($key))">{{ $key === 'all' ? $total : $n($key) }}</span>
                </button>
            @endforeach
        </div>
    </section>

    {{-- The same child listed more than once: merge before inviting. --}}
    @foreach($dupes->take(3) as $d)
        @php($who = $d['who'])
        <div class="fa-notice" role="note" data-dupe-notice>
            <p>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 9v4m0 4h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>
                <span><b>{{ $d['name'] }}</b> has {{ $d['count'] }} records in {{ $roomLabel($d['room'] ?: 'No room') }}, shown once here. Merge the records so {{ $who ? (count($who) > 1 ? implode(', ', array_slice($who, 0, -1)).' or '.end($who) : $who[0]) : 'the family' }} sees {{ \Illuminate\Support\Str::before($d['name'], ' ') }} once in the app.
                    <span class="fa-small fa-muted" style="display: block;">Records:
                        @foreach($d['lans'] as $l)<a href="{{ route('children.show', ['child' => $l]) }}" data-dupe-record>LAN {{ $l }}</a>{{ $loop->last ? '' : ', ' }}@endforeach
                    </span>
                </span>
            </p>
            <button type="button" class="fa-btn fa-btn-sm fa-btn-warn" @click="task = 'all'; room = 'all'; q = @js($d['name'])">Show {{ \Illuminate\Support\Str::before($d['name'], ' ') }}</button>
        </div>
    @endforeach
    @if($dupes->count() > 3)
        <p class="fa-small fa-muted" style="margin: -8px 0 0;">And {{ $dupes->count() - 3 }} more {{ $dupes->count() - 3 === 1 ? 'child is' : 'children are' }} kept as more than one record.</p>
    @endif

    {{-- Rooms and search. --}}
    <div class="fa-filters">
        <div class="fa-rooms" role="group" aria-label="Classroom">
            <button type="button" class="fa-room" :aria-pressed="room === 'all' ? 'true' : 'false'" aria-pressed="true" @click="setRoom('all')" data-room-chip="all">All rooms</button>
            @foreach($groups->keys() as $room)
                <button type="button" class="fa-room" :aria-pressed="room === @js($room) ? 'true' : 'false'" aria-pressed="false" @click="setRoom(@js($room))" data-room-chip="{{ $room }}">{{ $roomLabel($room) }}</button>
            @endforeach
        </div>
        <label class="fa-search">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <span class="sr-only">Search child or grown-up</span>
            <input type="search" x-model.debounce.200ms="q" value="{{ $search }}" placeholder="Search child or grown-up" autocomplete="off" data-search>
        </label>
    </div>

    {{-- The children, a group a room. --}}
    <section class="fa-card fa-list" aria-label="Children">
        <div class="fa-bulk" data-bulk>
            <p>
                <span x-show="picked.length === 0">Select families to generate or print codes in bulk</span>
                <span x-show="picked.length > 0" style="display: none;"><span x-text="picked.length"></span> selected · families needing a choice are skipped</span>
            </p>
            <div class="fa-actions">
                <button type="button" class="fa-btn fa-btn-sm fa-btn-pri" disabled :disabled="picked.length === 0 || bulkBusy" @click="bulk()" data-bulk-generate x-text="bulkBusy ? 'Making codes…' : 'Generate codes for selected'">Generate codes for selected</button>
                <button type="button" class="fa-btn fa-btn-sm" disabled :disabled="picked.length === 0" @click="printPicked()" data-bulk-print>Print codes for selected</button>
            </div>
        </div>
        <div class="fa-scroll">
            <table class="fa-tbl" data-parent-table>
                <thead>
                    <tr>
                        <th scope="col" class="fa-check"><input type="checkbox" aria-label="Select every family shown" :checked="allPicked()" @change="toggleAll()" data-select-all></th>
                        <th scope="col">Child</th><th scope="col">App grown-up</th><th scope="col">Cell</th><th scope="col">Status</th><th scope="col">Next step</th>
                    </tr>
                </thead>
                @foreach($groups as $room => $rows)
                    <tbody data-group="{{ $room }}">
                        <tr class="fa-group" x-show="inGroup(@js($room)) > 0">
                            <td colspan="6">{{ $roomLabel($room) }} <span>· <span x-text="inGroup(@js($room))">{{ $rows->count() }}</span> <span x-text="inGroup(@js($room)) === 1 ? 'child' : 'children'">{{ $rows->count() === 1 ? 'child' : 'children' }}</span></span></td>
                        </tr>
                        @foreach($rows as $row)
                            @include('parent-app._row', ['row' => $row, 'just' => null])
                        @endforeach
                    </tbody>
                @endforeach
            </table>
        </div>
        <div class="fa-empty fa-muted" x-show="shown() === 0" @if($total > 0) style="display: none;" @endif data-empty>
            @if($total === 0)
                No children on the list yet.
            @else
                <span x-text="q.trim() !== '' ? 'No child or grown-up matches “' + q.trim() + '” here.' : 'Nothing to do here — nice.'"></span>
            @endif
        </div>
    </section>

    {{-- The invite code: shown after Generate, Show code or Regenerate. --}}
    <template x-if="modal">
        <div class="fa-veil" @click.self="close()" data-code-modal>
            <div class="fa-modal" role="dialog" aria-modal="true" aria-labelledby="fa-modal-title">
                <div class="fa-modal-head">
                    <div>
                        <p class="fa-caps">Invite code</p>
                        <h2 id="fa-modal-title" x-text="modal.title"></h2>
                        <p class="fa-small fa-muted" style="margin: 0;" x-text="modal.sub"></p>
                    </div>
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <span class="fa-chip" :class="modal.status === 'active' ? 'fa-acc' : 'fa-bad'"><span class="fa-dot" aria-hidden="true"></span><span x-text="modal.status === 'active' ? 'Active' : (modal.status === 'locked' ? 'Locked' : 'Expired')"></span></span>
                        <button type="button" class="fa-x" x-ref="close" @click="close()" aria-label="Close">×</button>
                    </div>
                </div>
                <div class="fa-modal-body">
                    <div class="fa-well">
                        <img :src="modal.qr" :alt="'QR code for ' + modal.title" width="148" height="148">
                        <div style="min-width: 0; display: flex; flex-direction: column; gap: 6px;">
                            <p class="fa-caps">Code</p>
                            <div class="fa-code" x-text="modal.code" data-modal-code></div>
                            <p class="fa-caps" style="margin-top: 6px;">Link</p>
                            <div class="fa-linktext" x-text="modal.link"></div>
                            <p class="fa-small fa-muted" style="margin: 4px 0 0;">Expires <span x-text="modal.expires"></span></p>
                        </div>
                    </div>
                    <div>
                        <p class="fa-caps" style="margin-bottom: 6px;">Message to send</p>
                        <div class="fa-msg" x-text="modal.message" data-modal-message></div>
                    </div>
                    <div class="fa-grid3">
                        <button type="button" class="fa-btn" @click="copy('code')" x-text="copied === 'code' ? 'Copied ✓' : 'Copy code'"></button>
                        <button type="button" class="fa-btn" @click="copy('link')" x-text="copied === 'link' ? 'Copied ✓' : 'Copy link'"></button>
                        <button type="button" class="fa-btn fa-btn-pri" @click="copy('message')" x-text="copied === 'message' ? 'Copied ✓' : 'Copy message'"></button>
                        <button type="button" class="fa-btn" x-show="canShare" @click="share()">Share…</button>
                        <a class="fa-btn" :href="modal.urls.print" target="_blank" rel="noopener">Print slip</a>
                    </div>
                </div>
                <div class="fa-modal-foot">
                    <p class="fa-small fa-muted">Regenerating or revoking stops the old code working right away.</p>
                    <div class="fa-actions">
                        <button type="button" class="fa-btn fa-btn-sm" @click="regen(modal.id, modalLan)" :disabled="busy[modalLan]">↺ Regenerate</button>
                        <button type="button" class="fa-btn fa-btn-sm fa-btn-danger" @click="revoke()" :disabled="busy[modalLan]" x-show="modal.status === 'active'">Revoke</button>
                    </div>
                </div>
            </div>
        </div>
    </template>

    <div class="fa-toast" :class="toastBad && 'bad'" x-show="toast !== ''" x-text="toast" role="status" aria-live="polite" style="display: none;"></div>
</div>
@endsection
