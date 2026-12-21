@extends('layouts.app')
@section('title', 'Calendar')
@section('content')
@php
    $prev = $first->copy()->subMonth()->format('Y-m');
    $next = $first->copy()->addMonth()->format('Y-m');
    $query = fn ($m) => array_filter(['month' => $m]);
    $eventJson = $events->mapWithKeys(fn ($e) => [$e->id => [
        'id' => $e->id, 'kind' => $e->kind, 'title' => $e->title,
        'starts_on' => $e->starts_on->toDateString(), 'ends_on' => $e->ends_on?->toDateString() ?? '',
        'start_time' => $e->start_time ?? '', 'end_time' => $e->end_time ?? '',
        'rooms' => $e->rooms ?? [], 'detail' => $e->detail ?? '',
        'when' => $e->datesLabel().($e->timeLabel() ? ' · '.$e->timeLabel() : ''), 'roomsLabel' => $e->roomsLabel(),
        'by' => $e->creator?->name,
    ]]);
    $closureJson = collect($weeks)->flatten(1)->pluck('closure')->filter()->unique('id')->mapWithKeys(fn ($c) => [$c->id => [
        'id' => $c->id, 'label' => $c->label(), 'reason' => $c->reason ?? '', 'date' => $c->closed_on->toDateString(), 'when' => $c->closed_on->format('l, F j, Y'), 'rule' => (bool) $c->holiday_rule_id,
    ]]);
    // After a refused save the dialog opens again with what was typed.
    $reopen = $errors->any() && old('_dialog') ? [
        'mode' => old('_dialog'), 'id' => old('_id'),
        'form' => ['kind' => old('kind', 'event'), 'title' => old('title', ''), 'starts_on' => old('starts_on', ''), 'ends_on' => old('ends_on', ''),
            'start_time' => old('start_time', ''), 'end_time' => old('end_time', ''), 'rooms' => old('rooms', []), 'detail' => old('detail', '')],
    ] : null;
@endphp
<div class="cal" x-data="calendarPage(@js($eventJson), @js($closureJson), @js($reopen))" @keydown.escape.window="close()">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <x-page-title eyebrow="Families" title="Calendar" subtitle="Holidays, closed days, early closes and events. Parents see them in the AngelNest app; children's birthdays are for staff only."/>
        @if($canEdit)
            <button type="button" class="cal-btn primary" @click="add()" data-add-event>+ Add to calendar</button>
        @endif
    </div>

    @if(session('success'))<div class="mt-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-200" data-flash>{{ session('success') }}</div>@endif
    @if($errors->any() && ! old('_dialog'))<div class="mt-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-800 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-200" data-flash-error>@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    @if(session('warning'))<div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200" data-flash>{{ session('warning') }}</div>@endif

    @if($birthdaysToday->isNotEmpty())
        {{-- Today's birthdays (Dec 2026): a banner with a burst of confetti.
             Staff only; a still banner for anyone who asks for less motion. --}}
        <div class="cal-party mt-5" role="status" data-birthday-banner>
            <div class="cal-confetti" aria-hidden="true">@for($i = 0; $i < 24; $i++)<i style="--x: {{ ($i * 37) % 100 }}%; --d: {{ 2.2 + ($i % 5) * 0.35 }}s; --delay: {{ ($i % 8) * 0.18 }}s; --r: {{ ($i * 53) % 360 }}deg;" class="c{{ $i % 5 }}"></i>@endfor</div>
            <span class="cal-party-cake" aria-hidden="true">🎂</span>
            <div class="cal-party-text">
                <b>Happy birthday{{ $birthdaysToday->count() > 1 ? 's' : '' }} today!</b>
                <span>@foreach($birthdaysToday as $b){{ $loop->first ? '' : ($loop->last ? ' and ' : ', ') }}<strong>{{ $b['name'] }}</strong> turns {{ $b['turns'] }}@if($b['room']) <small>({{ $b['room'] }})</small>@endif @endforeach</span>
            </div>
        </div>
    @endif

    <div class="cal-layout mt-5">
        <section class="glass-card cal-month rounded-2xl" data-calendar-month="{{ $month }}">
            <header class="cal-head">
                <div class="cal-nav">
                    <a class="cal-btn icon" href="{{ route('calendar.index', $query($prev)) }}" aria-label="Previous month" data-prev>‹</a>
                    <h2>{{ $first->format('F Y') }}</h2>
                    <a class="cal-btn icon" href="{{ route('calendar.index', $query($next)) }}" aria-label="Next month" data-next>›</a>
                    @if($month !== now()->format('Y-m'))<a class="cal-btn sm" href="{{ route('calendar.index', $query(null)) }}">Today</a>@endif
                </div>
            </header>
            <div class="cal-legend">
                <span><i class="closed"></i>Closed</span><span><i class="early_close"></i>Early close</span><span><i class="event"></i>Event</span><span><i class="birthday"></i>Birthday</span>
                @if($canEdit)<span class="cal-drag-hint">Wrong day? Drag an entry to move it.</span>@endif
            </div>
            <div class="cal-grid" role="grid">
                @foreach(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $i => $d)<div class="cal-dow {{ $i > 4 ? 'we' : '' }}">{{ $d }}</div>@endforeach
                @foreach($weeks as $week)
                    @foreach($week as $cell)
                        @php($date = $cell['date'])
                        <div class="cal-day {{ $cell['inMonth'] ? '' : 'out' }} {{ $date->isWeekend() ? 'we' : '' }} {{ $date->isToday() ? 'today' : '' }} {{ $cell['closure'] ? 'is-closed' : '' }}"
                             data-day="{{ $date->toDateString() }}"
                             @if($canEdit) :class="dropDay === '{{ $date->toDateString() }}' && (canDrop('{{ $date->toDateString() }}', {{ $date->isWeekend() || $cell['closure'] ? 'true' : 'false' }}) ? 'drop-ok' : 'drop-no')" @dragover.prevent="dropDay = '{{ $date->toDateString() }}'" @dragleave="if (dropDay === '{{ $date->toDateString() }}' && ! $el.contains($event.relatedTarget)) dropDay = null" @drop.prevent="drop('{{ $date->toDateString() }}', {{ $date->isWeekend() || $cell['closure'] ? 'true' : 'false' }})" @endif
                             @if($canEdit && ! $cell['closure']) @click.self="add('{{ $date->toDateString() }}')" @endif>
                            <span class="cal-num" @if($canEdit && ! $cell['closure']) @click="add('{{ $date->toDateString() }}')" @endif>{{ $date->day }}</span>
                            @if($cell['closure'])
                                <button type="button" class="cal-chip closed" @if($canEdit) draggable="true" @dragstart="dragStart($event, 'closure', {{ $cell['closure']->id }}, '{{ $date->toDateString() }}')" @dragend="dragEnd()" @endif @click="openClosure({{ $cell['closure']->id }})" data-closure="{{ $cell['closure']->id }}" title="{{ $cell['closure']->label() }}">{{ $cell['closure']->label() }}</button>
                            @endif
                            @foreach($cell['events'] as $e)
                                <button type="button" class="cal-chip {{ $e->kind }}" @if($canEdit) draggable="true" @dragstart="dragStart($event, 'event', {{ $e->id }}, '{{ $date->toDateString() }}')" @dragend="dragEnd()" @endif @click="openEvent({{ $e->id }})" data-event="{{ $e->id }}" title="{{ $e->title }}{{ $e->timeLabel() ? ' · '.$e->timeLabel() : '' }} · {{ $e->roomsLabel() }}">
                                    @if($e->isEarlyClose())<b>{{ \Illuminate\Support\Carbon::createFromFormat('H:i', $e->end_time)->format('g:i') }}</b> @elseif($e->start_time && $e->starts_on->isSameDay($date))<b>{{ \Illuminate\Support\Carbon::createFromFormat('H:i', $e->start_time)->format('g:i') }}</b> @endif{{ $e->title }}@unless($e->forWholeCentre())<small> · {{ $e->roomsLabel() }}</small>@endunless
                                </button>
                            @endforeach
                            @foreach($cell['birthdays'] as $b)
                                <button type="button" class="cal-chip birthday {{ $date->isToday() ? 'is-today' : '' }}" id="birthday-{{ $b['child']->getKey() }}" @click="celebrate($event)" data-birthday="{{ $b['child']->getKey() }}" title="{{ $b['name'] }} turns {{ $b['turns'] }}{{ $b['room'] ? ' · '.$b['room'] : '' }}"><span class="cal-cake" aria-hidden="true">🎂</span> {{ $b['child']->first_name }} <small>· {{ $b['turns'] }}</small></button>
                            @endforeach
                        </div>
                    @endforeach
                @endforeach
            </div>
        </section>

        <aside class="glass-card cal-side rounded-2xl" data-upcoming>
            <h2>Coming up</h2>
            @forelse($upcoming as $u)
                <div class="cal-up">
                    <span class="cal-up-d {{ $u['kind'] }}"><b>{{ $u['date']->format('j') }}</b>{{ $u['date']->format('M') }}</span>
                    <div><b>{{ $u['title'] }}</b><small>{{ $u['when'] }}@if($u['rooms']) · {{ $u['rooms'] }}@endif</small></div>
                </div>
            @empty
                <p class="cal-faint">Nothing in the next two months.</p>
            @endforelse
            @if($canEdit)<p class="cal-faint" style="margin-top: 14px;">Holidays that come back every year are set on <a href="{{ route('holidays.index') }}" class="underline">Holidays &amp; Closures</a>.</p>@endif
        </aside>
    </div>

    {{-- One dialog for adding and changing; another for a closed day. --}}
    <div class="cal-back" x-show="mode" x-cloak @click.self="close()">
        @if($canEdit)
        <form class="cal-box" x-show="mode === 'add' || mode === 'edit'" method="POST"
              :action="mode === 'edit' ? @js(route('calendar.update', ['event' => '__ID__'])).replace('__ID__', id) : @js(route('calendar.store'))" data-event-form>
            @csrf
            <template x-if="mode === 'edit'"><input type="hidden" name="_method" value="PUT"></template>
            <input type="hidden" name="_dialog" :value="mode"><input type="hidden" name="_id" :value="id">
            <header class="cal-box-h">
                <h3 x-text="mode === 'edit' ? 'Change ' + (form.title || 'event') : 'Add to calendar'"></h3>
                <button type="button" class="cal-x" @click="close()" aria-label="Close">✕</button>
            </header>
            <div class="cal-box-b">
                @if($errors->any())<div class="cal-err" data-errors>@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

                <div class="cal-kinds" role="radiogroup" aria-label="What kind">
                    <template x-for="k in kinds" :key="k.v">
                        <label class="cal-kind" :class="form.kind === k.v && 'on'" x-show="mode === 'add' || k.v !== 'closed'">
                            <input type="radio" name="kind" :value="k.v" x-model="form.kind" class="sr-only">
                            <b x-text="k.t"></b><small x-text="k.s"></small>
                        </label>
                    </template>
                </div>
                {{-- Closed is a different record (a closed day, through Holidays &
                     Closures), not an event, so an entry is not turned into one in
                     place (QA, 22 Dec 2026). Said here rather than left missing. --}}
                <p class="cal-hint" x-show="mode === 'edit'" data-closed-hint>To close the center on this day instead, delete this entry and add the day again as <b>Closed</b> — a closed day also takes it off every room's attendance and the staff schedule.</p>

                <label class="cal-f"><span x-text="form.kind === 'closed' ? 'Reason (e.g. Christmas, Snow day)' : (form.kind === 'early_close' ? 'Title (optional)' : 'Name')"></span>
                    <input class="cal-inp" name="title" x-model="form.title" maxlength="120" :placeholder="form.kind === 'event' ? 'Picture day' : (form.kind === 'early_close' ? 'Early close' : 'Center closed')" data-field="title">
                </label>
                <div class="cal-row">
                    <label class="cal-f"><span>Date</span><input class="cal-inp" type="date" name="starts_on" x-model="form.starts_on" required data-field="starts_on"></label>
                    <label class="cal-f"><span>Last day <em>(optional)</em></span><input class="cal-inp" type="date" name="ends_on" x-model="form.ends_on" data-field="ends_on"></label>
                </div>
                <div class="cal-row" x-show="form.kind === 'event'">
                    <label class="cal-f"><span>Starts <em>(optional)</em></span><input class="cal-inp" type="time" name="start_time" x-model="form.start_time" :disabled="form.kind !== 'event'" data-field="start_time"></label>
                    <label class="cal-f"><span>Ends <em>(optional)</em></span><input class="cal-inp" type="time" name="end_time" x-model="form.end_time" :disabled="form.kind !== 'event'" data-field="end_time"></label>
                </div>
                <label class="cal-f" x-show="form.kind === 'early_close'"><span>We close at</span>
                    <input class="cal-inp" type="time" name="end_time" x-model="form.end_time" :disabled="form.kind !== 'early_close'" :required="form.kind === 'early_close'" data-field="closes_at">
                </label>
                <p class="cal-hint" x-show="form.kind === 'closed'">Closing takes the day off every room's attendance schedule and the staff schedule. Weekends are skipped.</p>

                <label class="cal-f"><span>Note for families <em>(optional)</em></span>
                    <textarea class="cal-inp" name="detail" rows="2" maxlength="500" x-model="form.detail" placeholder="e.g. Please send your child in their best smile!" data-field="detail"></textarea>
                </label>
            </div>
            {{-- Delete asks first, in the dialog itself rather than the browser's
                 confirm() (QA, 22 Dec 2026). --}}
            <footer class="cal-box-f" x-show="! confirmingDelete">
                <button type="button" class="cal-btn danger" x-show="mode === 'edit'" @click="askDelete()" data-delete-event>Delete</button>
                <span style="flex: 1"></span>
                <button type="button" class="cal-btn" @click="close()">Cancel</button>
                <button type="submit" class="cal-btn primary" x-text="mode === 'edit' ? 'Save' : (form.kind === 'closed' ? 'Close the center' : 'Add')" data-save-event></button>
            </footer>
            <footer class="cal-box-f" x-show="confirmingDelete" x-cloak role="alertdialog" aria-labelledby="cal-delete-q" data-delete-confirm>
                <span id="cal-delete-q" style="flex: 1; font-size: 14px; font-weight: 600;" x-text="'Take ' + (form.title || 'this entry') + ' off the calendar?'"></span>
                <button type="button" class="cal-btn" @click="confirmingDelete = false" x-ref="keepIt">Keep it</button>
                <button type="button" class="cal-btn danger" @click="document.getElementById('cal-delete').submit()" data-delete-yes>Delete</button>
            </footer>
        </form>
        <form id="cal-delete" method="POST" :action="@js(route('calendar.destroy', ['event' => '__ID__'])).replace('__ID__', id)" class="hidden">@csrf @method('DELETE')</form>
        {{-- Dropped on another day: an event moves here; a closed day moves
             through the Holidays page's own code, then comes back. --}}
        <form id="cal-move-event" method="POST" :action="@js(route('calendar.move', ['event' => '__ID__'])).replace('__ID__', moving.id)" class="hidden" data-move-event>
            @csrf @method('PATCH')<input type="hidden" name="starts_on" :value="moving.to">
        </form>
        <form id="cal-move-closure" method="POST" :action="@js(route('holidays.update', ['holiday' => '__ID__'])).replace('__ID__', moving.id)" class="hidden" data-move-closure>
            @csrf @method('PUT')<input type="hidden" name="closed_on" :value="moving.to"><input type="hidden" name="reason" :value="moving.reason">
            <input type="hidden" name="return" value="calendar"><input type="hidden" name="month" :value="(moving.to || '').slice(0, 7)">
        </form>
        @endif

        {{-- A read-only card for teachers, and for a closed day. --}}
        <div class="cal-box" x-show="mode === 'view' || mode === 'closure'" data-event-card>
            <header class="cal-box-h">
                <h3 x-text="mode === 'closure' ? closure.label : view.title"></h3>
                <button type="button" class="cal-x" @click="close()" aria-label="Close">✕</button>
            </header>
            <div class="cal-box-b">
                <template x-if="mode === 'view'"><div class="cal-view">
                    <p><b x-text="view.when"></b></p><p class="cal-faint" x-text="view.roomsLabel"></p>
                    <p x-show="view.detail" x-text="view.detail" style="white-space: pre-line;"></p>
                </div></template>
                <template x-if="mode === 'closure'"><div class="cal-view">
                    <p><b x-text="closure.when"></b> · the center is closed.</p>
                    <p class="cal-faint" x-show="closure.rule">This is a yearly holiday. Change it on the Holidays &amp; Closures page.</p>
                </div></template>
            </div>
            @if($canEdit)
            <footer class="cal-box-f" x-show="mode === 'closure'">
                <form method="POST" :action="@js(route('holidays.destroy', ['holiday' => '__ID__'])).replace('__ID__', closure.id)" @submit="if (! confirm('Open ' + closure.when + ' again? Its attendance and staff shifts are put back.')) $event.preventDefault()">
                    @csrf @method('DELETE')
                    <input type="hidden" name="return" value="calendar"><input type="hidden" name="month" value="{{ $month }}">
                    <button type="submit" class="cal-btn danger" data-reopen>Open this day again</button>
                </form>
                <span style="flex: 1"></span>
                <button type="button" class="cal-btn" @click="close()">Close</button>
            </footer>
            @endif
        </div>
    </div>
</div>

<script>
    function calendarPage(events, closures, reopen) {
        const blank = { kind: 'event', title: '', starts_on: '', ends_on: '', start_time: '', end_time: '', rooms: [], detail: '' };
        return {
            mode: null, id: null, form: { ...blank }, view: {}, closure: {}, confirmingDelete: false,
            canEdit: @js($canEdit),
            kinds: [
                { v: 'event', t: 'Event', s: 'Open as normal' },
                { v: 'early_close', t: 'Early close', s: 'Closes early' },
                { v: 'closed', t: 'Closed', s: 'Holiday, snow day' },
            ],
            init() {
                if (reopen) { this.mode = reopen.mode; this.id = reopen.id; this.form = { ...blank, ...reopen.form, rooms: reopen.form.rooms || [] }; }
            },
            add(day = '') {
                if (! this.canEdit) return;
                this.id = null; this.form = { ...blank, rooms: [], starts_on: day }; this.mode = 'add';
            },
            openEvent(id) {
                const e = events[id];
                if (! e) return;
                if (! this.canEdit) { this.view = e; this.mode = 'view'; return; }
                this.id = id; this.form = { ...blank, ...e, rooms: [...e.rooms] }; this.mode = 'edit'; this.confirmingDelete = false;
            },
            openClosure(id) { this.closure = closures[id] || {}; this.mode = 'closure'; },
            close() { this.mode = null; this.confirmingDelete = false; },
            askDelete() { this.confirmingDelete = true; this.$nextTick(() => this.$refs.keepIt?.focus()); },

            // A birthday chip: a small burst of confetti from where it was
            // clicked. Nothing to open; the name, age and room are on the chip
            // and its tooltip. Still for anyone who asks for less motion.
            celebrate(ev) {
                const chip = ev.currentTarget;
                chip.classList.remove('pop'); void chip.offsetWidth; chip.classList.add('pop');
                if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
                const r = chip.getBoundingClientRect();
                const colors = ['#f472b6', '#facc15', '#60a5fa', '#34d399', '#a78bfa', '#fb923c'];
                for (let i = 0; i < 26; i++) {
                    const bit = document.createElement('i');
                    bit.className = 'cal-burst';
                    const angle = (Math.PI * 2 * i) / 26 + Math.random() * 0.4;
                    const dist = 40 + Math.random() * 60;
                    bit.style.cssText = `left:${r.left + r.width / 2}px;top:${r.top + r.height / 2}px;background:${colors[i % colors.length]};--dx:${Math.cos(angle) * dist}px;--dy:${Math.sin(angle) * dist - 30}px;--rot:${Math.random() * 540}deg`;
                    document.body.appendChild(bit);
                    bit.addEventListener('animationend', () => bit.remove());
                }
            },

            // Drag an entry to another day. A multi-day event moves by the
            // days between where it was grabbed and where it is dropped.
            drag: null, dropDay: null, moving: { id: null, to: '', reason: '' },
            dragStart(e, type, id, grabbed) {
                this.drag = { type, id, grabbed };
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', type + ':' + id);
            },
            dragEnd() { this.drag = null; this.dropDay = null; },
            shift(day, by) { const d = new Date(day + 'T12:00:00Z'); d.setUTCDate(d.getUTCDate() + by); return d.toISOString().slice(0, 10); },
            days(a, b) { return Math.round((new Date(b + 'T12:00:00Z') - new Date(a + 'T12:00:00Z')) / 86400000); },
            // A closed day can only land on an open weekday; an event anywhere.
            canDrop(day, weekendOrClosed) {
                if (! this.drag || day === this.drag.grabbed) return false;
                return this.drag.type === 'event' || ! weekendOrClosed;
            },
            drop(day, weekendOrClosed) {
                const d = this.drag;
                const ok = this.canDrop(day, weekendOrClosed);
                this.dragEnd();
                if (! d || ! ok) return;
                if (d.type === 'event') {
                    const e = events[d.id];
                    this.moving = { id: d.id, to: this.shift(e.starts_on, this.days(d.grabbed, day)), reason: '' };
                    this.$nextTick(() => document.getElementById('cal-move-event').submit());
                } else {
                    const c = closures[d.id];
                    if (! confirm('Move ' + c.label + ' to ' + new Date(day + 'T12:00:00Z').toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric', timeZone: 'UTC' }) + '? Attendance and staff shifts move with it.')) return;
                    this.moving = { id: d.id, to: day, reason: c.reason };
                    this.$nextTick(() => document.getElementById('cal-move-closure').submit());
                }
            },
        };
    }
</script>

<style>
    .cal-layout { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 20px; align-items: start; }
    @media (max-width: 1100px) { .cal-layout { grid-template-columns: 1fr; } }
    .cal-month { padding: 18px; }
    .cal-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; }
    .cal-nav { display: flex; align-items: center; gap: 8px; }
    .cal-nav h2 { font-size: 20px; font-weight: 700; min-width: 170px; text-align: center; }
    .cal-legend { display: flex; gap: 14px; margin: 10px 0 12px; font-size: 12px; color: #6b7280; }
    .cal-legend span { display: inline-flex; align-items: center; gap: 6px; }
    .cal-legend i { width: 10px; height: 10px; border-radius: 3px; display: inline-block; }
    .cal-legend i.closed, .cal-chip.closed { background: #fde2e1; color: #9f1d1d; }
    .cal-legend i.early_close, .cal-chip.early_close { background: #fdecc8; color: #8a4b08; }
    .cal-legend i.event, .cal-chip.event { background: #dbe8fb; color: #1f4e8c; }
    .cal-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)) repeat(2, minmax(0, .6fr)); gap: 6px; }
    .cal-dow { font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #7d8399; text-align: center; padding-bottom: 2px; }
    .cal-day { min-height: 104px; border: 1px solid #e3e6ee; border-radius: 12px; padding: 6px; background: #fff; display: flex; flex-direction: column; gap: 4px; min-width: 0; }
    .cal-day.we { background: #f7f8fb; }
    .cal-day.out { opacity: .45; }
    .cal-day.today { border-color: #2563eb; box-shadow: 0 0 0 1px #2563eb inset; }
    .cal-day.is-closed { background: #fff6f5; }
    .cal-num { font-size: 12.5px; font-weight: 600; color: #4b5163; align-self: flex-start; padding: 1px 6px; border-radius: 999px; }
    .cal-day.today .cal-num { background: #2563eb; color: #fff; }
    @if($canEdit) .cal-day:not(.is-closed) { cursor: pointer; } .cal-day:not(.is-closed):hover { border-color: #b9c3d8; } @endif
    .cal-chip { display: block; width: 100%; text-align: left; font-size: 12px; line-height: 1.3; border-radius: 7px; padding: 3px 7px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 600; cursor: pointer; }
    .cal-chip b { font-weight: 800; } .cal-chip small { font-weight: 500; opacity: .8; }
    .cal-chip:hover { filter: brightness(.96); }
    .cal-chip[draggable="true"] { cursor: grab; } .cal-chip[draggable="true"]:active { cursor: grabbing; }
    .cal-day.drop-ok { border-color: #1e5a96; box-shadow: 0 0 0 2px #1e5a96 inset; background: #eef5fd; }
    .cal-day.drop-no { border-color: #e7b4ae; background: #fdf2f1; cursor: not-allowed; }
    .cal-drag-hint { margin-left: auto; font-style: italic; }
    .cal-side { padding: 18px; }
    .cal-side h2 { font-size: 15px; font-weight: 700; margin-bottom: 10px; }
    .cal-up { display: flex; gap: 12px; align-items: center; padding: 8px 0; border-top: 1px solid #eef0f5; }
    .cal-up:first-of-type { border-top: 0; }
    .cal-up-d { width: 44px; flex: none; text-align: center; border-radius: 10px; padding: 4px 0; font-size: 10.5px; text-transform: uppercase; font-weight: 700; }
    .cal-up-d b { display: block; font-size: 17px; line-height: 1.1; }
    .cal-up-d.closed { background: #fde2e1; color: #9f1d1d; } .cal-up-d.early_close { background: #fdecc8; color: #8a4b08; } .cal-up-d.event { background: #dbe8fb; color: #1f4e8c; }
    .cal-up b { font-size: 13.5px; } .cal-up small { display: block; font-size: 12px; color: #6b7280; }
    .cal-faint { font-size: 12.5px; color: #7d8399; }

    /* Children's birthdays (Dec 2026). Staff only. */
    .cal-legend i.birthday, .cal-chip.birthday, .cal-up-d.birthday { background: linear-gradient(135deg, #fde7f3, #fff1c9); color: #9d174d; }
    .cal-chip.birthday { position: relative; }
    .cal-cake { display: inline-block; transform-origin: 50% 90%; }
    .cal-chip.birthday:hover .cal-cake { animation: cal-wiggle .6s ease-in-out; }
    .cal-chip.birthday.is-today { box-shadow: 0 0 0 1.5px #f472b6 inset; animation: cal-glow 2.4s ease-in-out infinite; }
    .cal-chip.birthday.is-today .cal-cake { animation: cal-bounce 1.2s ease-in-out infinite; }
    .cal-chip.birthday.pop { animation: cal-pop .45s cubic-bezier(.3, 1.6, .5, 1); }
    .cal-burst { position: fixed; z-index: 80; width: 7px; height: 9px; border-radius: 2px; pointer-events: none; animation: cal-burst .9s cubic-bezier(.15, .7, .4, 1) forwards; }
    @keyframes cal-wiggle { 0%, 100% { transform: rotate(0); } 25% { transform: rotate(-14deg); } 75% { transform: rotate(14deg); } }
    @keyframes cal-bounce { 0%, 100% { transform: translateY(0) scale(1); } 40% { transform: translateY(-3px) scale(1.15); } 60% { transform: translateY(0) scale(.95); } }
    @keyframes cal-glow { 0%, 100% { box-shadow: 0 0 0 1.5px #f472b6 inset, 0 0 0 0 rgba(244, 114, 182, 0); } 50% { box-shadow: 0 0 0 1.5px #f472b6 inset, 0 0 10px 2px rgba(244, 114, 182, .45); } }
    @keyframes cal-pop { 0% { transform: scale(1); } 40% { transform: scale(1.08); } 100% { transform: scale(1); } }
    @keyframes cal-burst { 0% { transform: translate(-50%, -50%) rotate(0); opacity: 1; } 100% { transform: translate(calc(-50% + var(--dx)), calc(-50% + var(--dy) + 40px)) rotate(var(--rot)); opacity: 0; } }

    .cal-party { position: relative; overflow: hidden; display: flex; align-items: center; gap: 14px; padding: 14px 18px; border-radius: 16px; border: 1px solid #f9c6de; background: linear-gradient(110deg, #fff0f7, #fff8e1 55%, #eef6ff); color: #5b2140; }
    .cal-party-cake { font-size: 34px; line-height: 1; animation: cal-bounce 1.4s ease-in-out infinite; transform-origin: 50% 90%; position: relative; z-index: 1; }
    .cal-party-text { position: relative; z-index: 1; font-size: 14px; }
    .cal-party-text b { display: block; font-size: 16px; color: #9d174d; }
    .cal-party-text small { color: #8a5a73; }
    .cal-confetti { position: absolute; inset: 0; pointer-events: none; }
    .cal-confetti i { position: absolute; top: -12px; left: var(--x); width: 7px; height: 11px; border-radius: 2px; opacity: 0; transform: rotate(var(--r)); animation: cal-fall var(--d) linear var(--delay) 3 forwards; }
    .cal-confetti i.c0 { background: #f472b6; } .cal-confetti i.c1 { background: #facc15; } .cal-confetti i.c2 { background: #60a5fa; } .cal-confetti i.c3 { background: #34d399; } .cal-confetti i.c4 { background: #a78bfa; }
    @keyframes cal-fall { 0% { opacity: 0; transform: translateY(0) rotate(var(--r)); } 10% { opacity: 1; } 100% { opacity: 0; transform: translateY(110px) rotate(calc(var(--r) + 360deg)); } }
    .dark .cal-party { background: linear-gradient(110deg, #3a1f2e, #3a321b 55%, #1d2a3d); border-color: #5a2a43; color: #f6dbe8; }
    .dark .cal-party-text b { color: #f9a8d4; } .dark .cal-party-text small { color: #d6a8bf; }
    .dark .cal-legend i.birthday, .dark .cal-chip.birthday, .dark .cal-up-d.birthday { background: linear-gradient(135deg, #4a1f36, #4a3d1a); color: #fbcfe8; }
    @media (prefers-reduced-motion: reduce) {
        .cal-cake, .cal-party-cake, .cal-chip.birthday, .cal-confetti i { animation: none !important; }
        .cal-confetti { display: none; }
    }
    .cal-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 1px solid #d5d9e4; background: #fff; color: #1f2433; border-radius: 10px; padding: 8px 14px; font-size: 13.5px; font-weight: 600; }
    .cal-btn.sm { padding: 5px 10px; font-size: 12.5px; }
    .cal-btn.icon { width: 34px; height: 34px; padding: 0; font-size: 20px; line-height: 1; }
    .cal-btn.primary { background: #1e5a96; border-color: #1e5a96; color: #fff; }
    .cal-btn.danger { color: #b3261e; border-color: #f0c4c0; }
    .cal-back { position: fixed; inset: 0; background: rgba(15, 20, 35, .45); z-index: 60; display: flex; align-items: flex-start; justify-content: center; padding: 6vh 16px; overflow-y: auto; }
    .cal-box { background: #fff; border-radius: 16px; width: 100%; max-width: 540px; box-shadow: 0 20px 60px rgba(0, 0, 0, .25); }
    .cal-box-h { display: flex; align-items: center; justify-content: space-between; padding: 16px 20px; border-bottom: 1px solid #eef0f5; }
    .cal-box-h h3 { font-size: 17px; font-weight: 700; }
    .cal-x { font-size: 16px; color: #7d8399; padding: 4px 8px; }
    .cal-box-b { padding: 16px 20px; display: flex; flex-direction: column; gap: 12px; }
    .cal-box-f { display: flex; gap: 8px; align-items: center; padding: 14px 20px; border-top: 1px solid #eef0f5; }
    .cal-kinds { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
    .cal-kind { border: 1px solid #d5d9e4; border-radius: 12px; padding: 8px 10px; cursor: pointer; }
    .cal-kind b { display: block; font-size: 13.5px; } .cal-kind small { font-size: 11.5px; color: #7d8399; }
    .cal-kind.on { border-color: #1e5a96; box-shadow: 0 0 0 1px #1e5a96 inset; background: #f1f6fc; }
    .cal-f { display: flex; flex-direction: column; gap: 4px; font-size: 12.5px; font-weight: 600; color: #4b5163; min-width: 0; }
    .cal-f em { font-style: normal; font-weight: 400; color: #9aa0b2; }
    .cal-inp { border: 1px solid #d5d9e4; border-radius: 10px; padding: 8px 10px; font-size: 14px; font-weight: 400; color: #171b2b; width: 100%; background: #fff; }
    .cal-row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .cal-hint { font-size: 12.5px; color: #8a4b08; background: #fff7e8; border-radius: 10px; padding: 8px 10px; }
    .cal-err { background: #fdecea; color: #9f1d1d; border-radius: 10px; padding: 8px 12px; font-size: 13px; }
    .cal-view p { margin: 0 0 6px; font-size: 14px; }
    .dark .cal-day { background: #1b2030; border-color: #2c3346; } .dark .cal-day.we { background: #171b28; } .dark .cal-day.is-closed { background: #2a1d22; }
    .dark .cal-box, .dark .cal-inp, .dark .cal-btn { background: #1b2030; color: #e6e8ef; border-color: #2c3346; }
    .dark .cal-btn.primary { background: #2c6fb3; border-color: #2c6fb3; }
    .dark .cal-num { color: #c3c8d6; } .dark .cal-up { border-color: #2c3346; }
</style>
@endsection
