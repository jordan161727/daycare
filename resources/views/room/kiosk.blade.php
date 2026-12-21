<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- The center's name, as /kiosk does it, not config('app.name') —
         which is "Laravel" wherever APP_NAME was never set (QA K5, 16 Nov 2026). --}}
    <title>Room tablet · {{ $appName }}</title>
    @include('layouts.favicon')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
{{--
    The tablet that hangs in a classroom (HANDOFF §5.3).

    Same PIN as the staff time clock, a different question: "Coming into
    PreK?". It makes room check-ins — the thing the ratios are counted from —
    and it never clocks anybody out. The room it is in is said in the header
    on every screen, so a tablet carried into the wrong room is obvious from
    the door.

    Five screens: the keypad; the person's room screen (the big button for
    this room, the other rooms, a break); the done screen; and, behind the
    gear, an administrator's PIN (QA K4, 16 Nov 2026) and then the set-up
    screen where the room code from Settings → Rooms & hours tells the tablet
    which room it now is.

    Lengths and the idle clear come from config/kiosk.php (QA K1 and K3,
    16 Nov 2026): pin_length, room_code_length, idle_clear_seconds.

    Softer than the clock — a wash of the room's own color behind a white
    card — because it is read by somebody already in a room with children,
    not by somebody at the door with a coat on. Still no balloons.
--}}
<body class="kiosk-touch min-h-dvh text-slate-900 antialiased" style="background: linear-gradient(160deg, #eef2fb 0%, #f7f3fb 55%, #fdf6ec 100%)">
<x-old-browser-banner />

<div x-data="roomTablet()" x-init="focusEntry()" class="flex min-h-dvh flex-col">

    {{-- ---- the masthead: which room this is, always ----
         As the StaffFlow mock-up draws it (Jordan, 29 Oct 2026: "I want
         exactly this"): the centre's name in blue over "Room tablet · PreK",
         the time and the gear on the right. --}}
    @php
        // The mock-up's keys, shared by the PIN pad and the set-up pad.
        $key = 'h-14 rounded-[14px] border border-[#d5dbea] bg-white text-[22px] font-semibold text-[#1c2130] transition active:bg-[#eef1fb]';
        $keySm = 'h-14 rounded-[14px] border border-[#d5dbea] bg-[#f5f7fc] text-sm font-semibold text-[#5f6676] transition active:bg-[#eef1fb]';
    @endphp
    <header class="border-b border-[#e3e6ee] px-[18px] py-3.5">
        <div class="mx-auto flex max-w-xl items-center justify-between gap-4">
            <div class="flex min-w-0 flex-col">
                <span class="truncate text-base font-bold leading-tight text-[#1b5e91]">Little Angels</span>
                <span class="truncate text-xs leading-tight text-[#465577]">Room tablet · <b data-tablet-room x-text="room ?? 'no room yet'"></b></span>
            </div>

            <div class="flex shrink-0 items-center gap-2.5">
                <span class="text-lg font-semibold tabular-nums text-[#1c2130]" x-text="now"></span>
                @if($device)
                    {{-- The gear: the owner's exact request. Key the room code
                         here and the tablet is that room. --}}
                    <button type="button" @click.stop="openSetup()" aria-label="Set up this tablet" title="Set up this tablet" data-gear
                            class="grid h-9 w-9 place-items-center rounded-[10px] border border-[#d5dbea] bg-white text-[#5f6676] transition hover:border-[#9fb0d6] hover:text-[#1b5e91] active:bg-slate-50">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                    </button>
                @endif
            </div>
        </div>
    </header>

    @if(! $device)
        <main class="flex flex-1 items-center justify-center p-5">
            <div class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-10 text-center shadow-sm">
                <h1 class="text-xl font-bold">This tablet is not set up yet</h1>
                <p class="mt-2 text-slate-600">An administrator needs to pair it from Settings → Devices before it can take anyone.</p>
            </div>
        </main>
    @else
        {{-- The two keypads sit straight on the page near the top, as in the
             mock-up; the person's screen and the done screen keep the card. --}}
        <main class="flex flex-1 justify-center p-[18px]" :class="step === 'pin' || step === 'setup' || step === 'admin' ? 'items-start' : 'items-center'" @click="focusEntry()">

            {{-- ---- set-up, first: an administrator's PIN ----
                 QA K4, 16 Nov 2026: the gear no longer opens the room-code
                 pad for whoever taps it. A director keys their own staff PIN
                 first; the server checks it, and checks the go-ahead again
                 when the room code arrives. --}}
            <template x-if="step === 'admin'">
                <div class="flex w-full max-w-md flex-col items-center gap-3.5 pt-2.5 text-center" data-setup-admin>
                    <h1 class="text-[22px] font-bold text-[#1c2130]">Set up this tablet</h1>
                    <p class="text-sm leading-normal text-[#5f6676]">An administrator’s PIN first.<br>Right now this tablet is <b class="text-[#1c2130]" x-text="room ?? 'no room'"></b>.</p>

                    <div class="flex gap-3" aria-hidden="true" data-admin-dots>
                        <template x-for="i in pinLength" :key="i">
                            <span class="h-[15px] w-[15px] rounded-full border-2" :class="adminPin.length >= i ? 'border-[#1b5e91] bg-[#1b5e91]' : 'border-[#9fb0d6]'"></span>
                        </template>
                    </div>

                    <p x-show="problem" x-cloak class="rounded-[10px] bg-[#fff1f2] px-3 py-2 text-sm text-[#be123c]">
                        <span class="block font-semibold" x-text="problem?.title"></span>
                        <span class="text-[13px]" x-text="problem?.detail"></span>
                    </p>

                    <div class="grid w-full max-w-[300px] grid-cols-3 gap-2.5">
                        <template x-for="k in ['1','2','3','4','5','6','7','8','9']" :key="k">
                            <button type="button" @click="pressAdmin(k)" class="{{ $key }}" x-text="k"></button>
                        </template>
                        <button type="button" @click="adminPin = ''; armIdle()" class="{{ $keySm }}">Clear</button>
                        <button type="button" @click="pressAdmin('0')" class="{{ $key }}">0</button>
                        <button type="button" @click="adminPin = adminPin.slice(0, -1); armIdle()" aria-label="Delete one digit" class="{{ $keySm }}">⌫</button>
                    </div>

                    <button type="button" @click="reset()" class="rounded-xl border border-[#cfd3de] bg-white px-4 py-2.5 text-sm font-semibold text-[#1c2130] transition active:bg-slate-50">Cancel</button>
                </div>
            </template>

            {{-- ---- set-up, then: which room is this? ---- --}}
            <template x-if="step === 'setup'">
                <div class="flex w-full max-w-md flex-col items-center gap-3.5 pt-2.5 text-center" data-setup>
                    <h1 class="text-[22px] font-bold text-[#1c2130]">Set up this tablet</h1>
                    <p class="text-sm leading-normal text-[#5f6676]">Key the {{ $codeLength }}-digit room code.<br>Right now this tablet is <b class="text-[#1c2130]" x-text="room ?? 'no room'"></b>.</p>

                    <div class="flex gap-3" aria-hidden="true" data-code-dots>
                        <template x-for="i in codeLength" :key="i">
                            <span class="h-[15px] w-[15px] rounded-full border-2" :class="code.length >= i ? 'border-[#1b5e91] bg-[#1b5e91]' : 'border-[#9fb0d6]'"></span>
                        </template>
                    </div>

                    <p x-show="problem" x-cloak class="rounded-[10px] bg-[#fff1f2] px-3 py-2 text-sm text-[#be123c]">
                        <span class="block font-semibold" x-text="problem?.title"></span>
                        <span class="text-[13px]" x-text="problem?.detail"></span>
                    </p>

                    <div class="grid w-full max-w-[300px] grid-cols-3 gap-2.5">
                        <template x-for="k in ['1','2','3','4','5','6','7','8','9']" :key="k">
                            <button type="button" @click="pressCode(k)" class="{{ $key }}" x-text="k"></button>
                        </template>
                        <button type="button" @click="code = ''; armIdle()" class="{{ $keySm }}">Clear</button>
                        <button type="button" @click="pressCode('0')" class="{{ $key }}">0</button>
                        <button type="button" @click="code = code.slice(0, -1); armIdle()" aria-label="Delete one digit" class="{{ $keySm }}">⌫</button>
                    </div>

                    <button type="button" @click="reset()" class="rounded-xl border border-[#cfd3de] bg-white px-4 py-2.5 text-sm font-semibold text-[#1c2130] transition active:bg-slate-50">Cancel</button>
                </div>
            </template>

            {{-- ---- the keypad ---- --}}
            <template x-if="step === 'pin'">
                <div class="flex w-full max-w-md flex-col items-center gap-3.5 pt-2.5 text-center">
                    <h1 class="text-[22px] font-bold text-[#1c2130]" data-keypad-title>Coming into <span x-text="room ?? 'this room'"></span>?</h1>
                    {{-- The staff PIN, not the parents' (QA K1, 16 Nov 2026):
                         "the front door" read as the parents' door kiosk. --}}
                    <p class="text-sm text-[#5f6676]">Same PIN as the staff time clock</p>

                    <p x-show="! room" x-cloak class="w-full max-w-[300px] rounded-xl bg-amber-50 px-4 py-3 text-[13px] text-amber-900 ring-1 ring-amber-200" data-no-room>
                        This tablet has not been told which room it is in. Tap ⚙ and key the room code from Settings → Rooms &amp; hours.
                    </p>

                    <form @submit.prevent="identify()" autocomplete="off" class="flex w-full flex-col items-center gap-3.5">
                        {{-- Out of sight, for a card reader: it types fast and
                             presses Enter. Keyed PINs submit at
                             config('kiosk.pin_length') digits (QA K1,
                             16 Nov 2026). inputmode none keeps the iPad's
                             keyboard away. --}}
                        <input x-ref="entry" x-model="entry" @input="armIdle()" type="text" inputmode="none"
                               name="kiosk-entry" autocomplete="off" autocorrect="off" spellcheck="false"
                               data-1p-ignore data-lpignore="true" data-form-type="other"
                               aria-label="Key your PIN"
                               class="pointer-events-none absolute h-px w-px opacity-0">

                        <div class="flex gap-3" aria-hidden="true" data-pin-dots>
                            <template x-for="i in pinLength" :key="i">
                                <span class="h-[15px] w-[15px] rounded-full border-2" :class="entry.length >= i ? 'border-[#1b5e91] bg-[#1b5e91]' : 'border-[#9fb0d6]'"></span>
                            </template>
                        </div>

                        <div class="grid w-full max-w-[300px] grid-cols-3 gap-2.5">
                            <template x-for="k in ['1','2','3','4','5','6','7','8','9']" :key="k">
                                <button type="button" @click="press(k)" class="{{ $key }}" x-text="k"></button>
                            </template>
                            <button type="button" @click="entry = ''; armIdle()" class="{{ $keySm }}">Clear</button>
                            <button type="button" @click="press('0')" class="{{ $key }}">0</button>
                            {{-- ⌫ takes one digit back (QA spec A3, 28 Oct 2026). --}}
                            <button type="button" @click="entry = entry.slice(0, -1); armIdle()" aria-label="Delete one digit" data-key-back class="{{ $keySm }}">⌫</button>
                        </div>
                    </form>

                    <p x-show="problem" x-cloak class="w-full max-w-[300px] rounded-xl px-4 py-3"
                       :class="problem?.kind === 'bad' ? 'bg-rose-50 text-rose-900 ring-1 ring-rose-200' : 'bg-amber-50 text-amber-900 ring-1 ring-amber-200'">
                        <span class="block font-bold" x-text="problem?.title"></span>
                        <span class="text-[13px]" x-text="problem?.detail"></span>
                    </p>
                </div>
            </template>

            <div x-show="step !== 'pin' && step !== 'setup' && step !== 'admin'" x-cloak class="w-full max-w-md overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div class="h-1.5" :style="`background: ${colour}`"></div>

                {{-- ---- one person: this room, another room, or a break ---- --}}
                <template x-if="step === 'rooms' && staff">
                    <div class="p-6" data-room-screen>
                        <h2 class="text-xl font-bold">Hi <span x-text="staff.first_name"></span></h2>

                        {{-- RULE: a room tap from a break ends the break. Said
                             before the tap, in bold, because it is a payroll
                             fact being made by a tap on a room. --}}
                        <p x-show="staff.on_break" x-cloak class="mt-2 rounded-xl bg-amber-50 px-3 py-2.5 text-[14px] leading-snug text-amber-900 ring-1 ring-amber-200" data-break-banner>
                            You’re on a break. Picking a room <b>ends your break</b>.
                        </p>

                        <p class="mt-2 text-[13px] text-slate-500" x-text="staff.now"></p>

                        <button x-show="staff.can_here" type="button" @click="punch('check_in', room)" :disabled="sending" data-check-in-here
                                class="mt-3 flex min-h-[4.5rem] w-full flex-col items-start justify-center rounded-xl bg-emerald-700 px-5 text-left text-white transition active:scale-[0.98] active:bg-emerald-800 disabled:opacity-40">
                            <span class="text-xl font-bold">Check into <span x-text="room"></span></span>
                            <span class="text-[13px] font-medium opacity-90" x-text="staff.here_sub"></span>
                        </button>

                        <p x-show="staff.is_here" x-cloak class="mt-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-[14px]" data-already-here>
                            You’re already checked into <b x-text="room"></b>.
                        </p>

                        <p class="mt-4 text-[11px] font-bold uppercase tracking-wider text-slate-400">Or another room</p>
                        <div class="mt-1.5 grid grid-cols-2 gap-2">
                            <template x-for="other in staff.rooms" :key="other.room">
                                <button type="button" @click="other.is_here ? null : punch('check_in', other.room)" :disabled="sending || other.is_here"
                                        class="flex min-h-14 flex-col items-start gap-0.5 rounded-xl border-2 border-slate-200 bg-white px-3 py-2 text-left transition active:scale-[0.98]"
                                        :class="other.is_here ? 'border-dashed bg-slate-50' : ''"
                                        :style="`border-left: 8px solid ${other.colour}`"
                                        :data-room-tile="other.room">
                                    <span class="text-[15px] font-bold" x-text="other.room"></span>
                                    <span class="text-[12px] text-slate-500" x-text="other.is_here ? 'You’re here' : other.sub"></span>
                                </button>
                            </template>
                        </div>

                        {{-- Out of the rooms (Jordan, 22 Dec 2026): Kitchen and
                             Chores for anybody, Admin for an administrator
                             only. Never counted in a ratio; the floor plan
                             counts who is there. --}}
                        <template x-if="(staff.places || []).length">
                            <div>
                                <p class="mt-4 text-[11px] font-bold uppercase tracking-wider text-slate-400">Or somewhere else</p>
                                <div class="mt-1.5 grid grid-cols-2 gap-2" data-place-tiles>
                                    <template x-for="place in staff.places" :key="place.area">
                                        <button type="button" @click="(place.is_here || ! place.allowed) ? null : punch('check_in', null, place.area)" :disabled="sending || place.is_here || ! place.allowed"
                                                class="flex min-h-14 flex-col items-start gap-0.5 rounded-xl border-2 border-slate-200 bg-white px-3 py-2 text-left transition active:scale-[0.98]"
                                                :class="place.is_here ? 'border-dashed bg-slate-50' : (place.allowed ? '' : 'border-dashed bg-slate-50 opacity-60')"
                                                :style="`border-left: 8px solid ${ { kitchen: '#f59e0b', chores: '#14b8a6', admin: '#64748b' }[place.area] }`"
                                                :data-place-tile="place.area">
                                            <span class="text-[15px] font-bold" x-text="place.label"></span>
                                            <span class="text-[12px] text-slate-500" x-text="place.is_here ? 'You’re here' : place.sub"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </template>

                        {{-- Start Break under another name. --}}
                        <button x-show="staff.can_break" type="button" @click="punch('break_start')" :disabled="sending" data-take-break
                                class="mt-3 flex w-full flex-col items-start rounded-xl bg-amber-600 px-4 py-3 text-left text-white transition active:scale-[0.98] active:bg-amber-700 disabled:opacity-40">
                            <span class="text-[16px] font-bold">Taking a break</span>
                            <span class="text-[13px] font-medium opacity-90">Same as Start Break at the door</span>
                        </button>

                        {{-- RULE: room tablets cannot clock anyone out. --}}
                        <p class="mt-3 text-center text-[12px] text-slate-400">Clock out at the front door.</p>

                        <button type="button" @click="reset()" class="mt-2 min-h-12 w-full rounded-xl border border-slate-200 text-[13px] font-semibold text-slate-500 transition active:bg-slate-50">Cancel</button>
                    </div>
                </template>

                {{-- ---- the confirmation ---- --}}
                <template x-if="step === 'done' && done">
                    <div class="p-10 text-center" data-done>
                        <span class="mx-auto grid h-14 w-14 place-items-center rounded-full text-2xl font-bold ring-1" aria-hidden="true"
                              :class="done.tone === 'brk' ? 'bg-amber-50 text-amber-700 ring-amber-200' : 'bg-emerald-50 text-emerald-700 ring-emerald-200'">✓</span>
                        <p class="mt-4 text-2xl font-bold" x-text="done.title"></p>
                        <p class="mt-2 text-[14px] leading-snug text-slate-600" x-text="done.sub"></p>
                        <p x-show="done.warning" x-cloak class="mt-4 rounded-xl bg-amber-50 px-4 py-3 text-left text-[13px] leading-snug text-amber-900 ring-1 ring-amber-200" data-short-warning>
                            ⚠ <span x-text="done.warning"></span>
                        </p>
                        <button type="button" @click="reset()" class="mt-7 min-h-12 w-full rounded-xl bg-indigo-600 text-[13px] font-semibold text-white transition active:bg-indigo-700">Done</button>
                    </div>
                </template>
            </div>
        </main>
    @endif
</div>

<script>
function roomTablet() { return {
    room: @js($device?->classroom),
    entry: '',
    code: '',
    adminPin: '',
    setupToken: null,
    sending: false,
    staff: null,
    ticket: null,
    done: null,
    problem: null,
    step: 'pin',   // 'pin' | 'rooms' | 'done' | 'admin' | 'setup'
    now: '',
    today: '',
    timer: null,
    idle: null,

    // From config/kiosk.php, not written in (QA K1 and K3, 16 Nov 2026).
    pinLength: @js($pinLength),
    codeLength: @js($codeLength),
    idleSeconds: @js($idleSeconds),

    init() {
        this.tick();
        setInterval(() => this.tick(), 10000);
        this.holdScreenAwake();

        // Put to sleep or switched away from mid-PIN: back to empty dots.
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') this.clearHalfTyped();
        });
    },

    /*
     * QA K3, 16 Nov 2026: whatever is half-typed — a PIN, an administrator's
     * PIN at the gear, a room code — is wiped after idleSeconds with no key
     * pressed. Every press restarts the count.
     */
    armIdle() {
        clearTimeout(this.idle);
        if (this.entry === '' && this.code === '' && this.adminPin === '') return;
        this.idle = setTimeout(() => this.clearHalfTyped(), this.idleSeconds * 1000);
    },

    clearHalfTyped() {
        clearTimeout(this.idle);
        if (this.sending) return;
        this.entry = '';
        this.code = '';
        this.adminPin = '';
    },

    get colour() {
        return @js(collect(\App\Services\ScheduleEditor::COLOURS)->map(fn ($c) => $c[1])->all())[this.room] ?? '#6366f1';
    },

    async holdScreenAwake() {
        if (@js(\App\Models\Setting::bool('kiosk.allow_sleep', false)) || ! ('wakeLock' in navigator)) return;

        const take = async () => { try { await navigator.wakeLock.request('screen'); } catch {} };
        document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') take(); });
        take();
    },

    tick() {
        // The center's time, as on the front door clock.
        const at = new Date();
        const zone = @js(config('app.timezone'));
        this.now = at.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', timeZone: zone });
        this.today = at.toLocaleDateString([], { weekday: 'long', day: 'numeric', month: 'long', timeZone: zone });
    },

    press(key) {
        this.entry += key;
        this.armIdle();
        if (this.entry.length === this.pinLength) this.identify();
    },

    focusEntry() {
        if (this.step !== 'pin') return;
        this.$nextTick(() => this.$refs.entry?.focus());
    },

    /* ---- the gear ---- */

    // QA K4, 16 Nov 2026: the gear opens on an administrator's PIN, and the
    // room-code pad only once the server has said yes to it.
    openSetup() {
        clearTimeout(this.timer);
        clearTimeout(this.idle);
        this.step = 'admin';
        this.adminPin = '';
        this.code = '';
        this.setupToken = null;
        this.problem = null;
        this.hold(60000);
    },

    pressAdmin(key) {
        this.adminPin = (this.adminPin + key).slice(0, this.pinLength);
        this.armIdle();
        if (this.adminPin.length === this.pinLength) this.authorize();
    },

    async authorize() {
        if (this.sending) return;
        clearTimeout(this.idle);
        this.sending = true;
        this.problem = null;

        try {
            const response = await window.postJson(@js(route('room.kiosk.setup.authorize')), { admin_pin: this.adminPin });
            const data = await response.json();

            if (data.status === 'ok') {
                this.setupToken = data.setup_token;
                this.step = 'setup';
            } else {
                this.problem = this.describe(data.status);
            }
        } catch {
            this.problem = this.describe('error');
        } finally {
            this.sending = false;
            this.adminPin = '';
            this.hold(60000);
        }
    },

    pressCode(key) {
        this.code = (this.code + key).slice(0, this.codeLength);
        this.armIdle();
        if (this.code.length === this.codeLength) this.setup();
    },

    async setup() {
        if (this.sending) return;
        clearTimeout(this.idle);
        this.sending = true;
        this.problem = null;

        try {
            // The go-ahead from the administrator's PIN rides with the code;
            // without it the server refuses the code, whatever the screen says.
            const response = await window.postJson(@js(route('room.kiosk.setup')), { code: this.code, setup_token: this.setupToken });
            const data = await response.json();

            if (data.status === 'needs_admin') {
                // Timed out, or the go-ahead was refused: back to the PIN.
                this.setupToken = null;
                this.step = 'admin';
                this.problem = this.describe('needs_admin');
                this.hold(60000);
            } else if (data.status === 'ok') {
                this.room = data.room;
                this.done = {
                    tone: 'ok',
                    title: `This tablet is now ${data.room}`,
                    sub: `Teachers who key their PIN here are checked into ${data.room}. The office sees it in Settings → Rooms & hours.`,
                    warning: null,
                };
                this.setupToken = null;
                this.step = 'done';
                this.hold(8000);
            } else {
                this.problem = data.status === 'bad_code'
                    ? { kind: 'bad', title: 'That’s not a room code', detail: '' }
                    : this.describe(data.status);
                this.hold(60000);
            }
        } catch {
            this.problem = this.describe('error');
        } finally {
            this.sending = false;
            this.code = '';
        }
    },

    /* ---- who is standing there ---- */

    async identify() {
        const value = this.entry.trim();
        if (value.length < this.pinLength || this.sending) return;

        clearTimeout(this.idle);
        this.sending = true;
        this.problem = null;

        try {
            // A whole PIN of digits is a PIN; anything longer came off a scanner.
            const isPin = value.length === this.pinLength && /^[0-9]+$/.test(value);
            const body = isPin ? { pin: value } : { card: value };
            const response = await window.postJson(@js(route('room.kiosk.identify')), body);
            const data = await response.json();

            if (data.status === 'done') {
                // Clocked in for them, placed here, nothing to pick.
                this.done = data.done;
                this.step = 'done';
                this.hold(10000);
            } else if (data.status === 'ok') {
                this.staff = data.staff;
                this.ticket = data.ticket;
                this.step = 'rooms';
                this.hold({{ \App\Http\Controllers\StaffClockController::TICKET_SECONDS }} * 1000);
            } else {
                this.problem = this.describe(data.status);
                this.hold(6000);
            }
        } catch {
            this.problem = this.describe('error');
            this.hold(6000);
        } finally {
            this.sending = false;
            this.entry = '';
        }
    },

    /* ---- the button they pressed ---- */

    async punch(action, room = null, place = null) {
        if (this.sending) return;
        this.sending = true;

        try {
            const response = await window.postJson(@js(route('room.kiosk.punch')), { ticket: this.ticket, action, room, place });
            const data = await response.json();

            if (data.status === 'ok') {
                this.done = data.done;
                this.staff = null;
                this.step = 'done';
                this.hold(6000);
                return;
            }

            this.staff = data.staff ?? null;
            this.step = this.staff ? 'rooms' : 'pin';
            this.problem = this.describe(data.status);
            this.hold(6000);
        } catch {
            this.problem = this.describe('error');
            this.hold(6000);
        } finally {
            this.sending = false;
        }
    },

    hold(ms) {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.reset(), ms);
    },

    reset() {
        clearTimeout(this.timer);
        clearTimeout(this.idle);
        this.staff = null;
        this.ticket = null;
        this.done = null;
        this.problem = null;
        this.entry = '';
        this.code = '';
        this.adminPin = '';
        this.setupToken = null;
        this.step = 'pin';
        this.focusEntry();
    },

    describe(status) {
        // No "ambiguous" answer any more: staff PINs are unique
        // (QA K2, 16 Nov 2026). US spelling on screen (QA K6).
        return {
            not_found: { kind: 'soft', title: 'Not recognized', detail: 'Try again, or ask the office.' },
            locked:    { kind: 'soft', title: 'Not recognized', detail: 'Try again shortly, or ask the office.' },
            inactive:  { kind: 'bad',  title: 'This PIN or card isn’t active — ask the office.', detail: 'It belongs to an account that can’t clock in right now.' },
            blocked:   { kind: 'bad',  title: 'Too many tries — ask the office.', detail: 'This screen takes cards and PINs again within {{ (int) config('kiosk.guess_decay_minutes') }} minutes.' },
            not_admin: { kind: 'bad',  title: 'Ask a director', detail: 'Only an administrator’s PIN can set up this tablet.' },
            needs_admin: { kind: 'bad', title: 'Key an administrator’s PIN again', detail: 'Setting up timed out — start again from the PIN.' },
            too_many:  { kind: 'bad',  title: 'Too many tries — wait {{ (int) config('kiosk.setup_decay_minutes') }} minutes', detail: 'Then try again, or ask the office.' },
            expired:   { kind: 'soft', title: 'That took too long', detail: 'Key your PIN again to carry on.' },
            stale:     { kind: 'soft', title: 'Something changed', detail: 'Your day moved on — here it is again.' },
            already_here: { kind: 'soft', title: 'You’re already here', detail: 'Nothing to change.' },
            no_room:   { kind: 'bad',  title: 'No room yet', detail: 'Tap ⚙ and key the room code first.' },
            unpaired:  { kind: 'bad',  title: 'Tablet not set up', detail: 'An administrator needs to pair this device.' },
        }[status] ?? { kind: 'bad', title: 'Something went wrong', detail: 'Try again in a moment.' };
    },
}; }
</script>
</body>
</html>
