{{-- The bell, right after the dark-mode switch (navbar.blade.php). --}}
    @if (($bell['show'] ?? false))
    {{-- The bell (Dec 2026): parents' messages, the calendar and children's
         birthdays (App\Services\StaffNotices). The office sees everything, a
         teacher their own rooms. Asks again every minute, so a parent's
         message shows without a reload. In the app only. --}}
    <div class="relative" x-data="staffBell(@js($bell['items']), {{ (int) $bell['unread'] }}, '{{ route('notifications.index') }}', '{{ route('notifications.read-all') }}')" @keydown.escape.window="open = false" @click.outside="open = false" data-bell>
        <button type="button" @click="open = !open" :aria-expanded="open ? 'true' : 'false'" class="nav-bell relative rounded-xl p-2 text-slate-500 hover:bg-slate-200 dark:text-slate-300 dark:hover:bg-slate-800" :class="ringing && 'is-ringing'" aria-label="Notifications" title="Notifications">
            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
            <span x-show="unread > 0" @if(! $bell['unread']) x-cloak @endif x-text="unread > 9 ? '9+' : unread" class="absolute -right-0.5 -top-0.5 grid h-4 min-w-4 place-items-center rounded-full bg-rose-500 px-1 text-[10px] font-bold leading-none text-white" data-bell-count>{{ $bell['unread'] > 9 ? '9+' : $bell['unread'] }}</span>
        </button>
        <div x-show="open" x-cloak x-transition.origin.top.right class="absolute right-0 top-full z-40 mt-2 w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-xl sm:w-96 dark:border-slate-700 dark:bg-slate-900" role="menu">
            <div class="flex items-center justify-between border-b border-slate-100 px-4 py-2.5 dark:border-slate-800">
                <span class="text-sm font-semibold text-slate-800 dark:text-slate-100">Notifications</span>
                <button type="button" x-show="unread > 0" @click="readAll()" class="text-xs font-medium text-indigo-600 hover:underline dark:text-indigo-400">Mark all read</button>
            </div>
            <div class="flex gap-1 border-b border-slate-100 px-3 py-2 text-xs dark:border-slate-800">
                <template x-for="f in filters" :key="f.v">
                    <button type="button" @click="filter = f.v" class="rounded-full px-2.5 py-1 font-medium" :class="filter === f.v ? 'bg-slate-800 text-white dark:bg-slate-100 dark:text-slate-900' : 'text-slate-500 hover:bg-slate-100 dark:text-slate-400 dark:hover:bg-slate-800'" x-text="f.t"></button>
                </template>
            </div>
            <ul class="max-h-96 overflow-y-auto">
                <template x-for="n in shown()" :key="n.id">
                    <li>
                        <a :href="n.href" class="flex gap-3 px-4 py-3 hover:bg-slate-50 dark:hover:bg-slate-800" :class="n.unread && 'bg-amber-50/70 dark:bg-amber-500/10'" data-notice>
                            <span class="text-xl leading-none" aria-hidden="true" x-text="n.icon"></span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium text-slate-800 dark:text-slate-100" x-text="n.title"></span>
                                <span class="block truncate text-xs text-slate-500 dark:text-slate-400" x-text="n.detail"></span>
                            </span>
                            <span class="shrink-0 text-[11px] text-slate-400" x-text="n.ago"></span>
                        </a>
                    </li>
                </template>
                <li x-show="shown().length === 0" class="px-4 py-6 text-center text-sm text-slate-500 dark:text-slate-400">Nothing here yet. Parents' messages, calendar changes and birthdays show here.</li>
            </ul>
        </div>
    </div>
    <script>
        function staffBell(items, unread, feed, readAllUrl) {
            return {
                open: false, items, unread, ringing: false, filter: 'all',
                filters: [{ v: 'all', t: 'All' }, { v: 'message', t: 'Messages' }, { v: 'event', t: 'Calendar' }, { v: 'birthday', t: 'Birthdays' }],
                init() { setInterval(() => this.refresh(), 60000); },
                shown() { return this.filter === 'all' ? this.items : this.items.filter(n => n.kind === this.filter || (this.filter === 'event' && n.kind === 'closed')); },
                async refresh() {
                    if (document.hidden) return;
                    try {
                        const r = await fetch(feed, { headers: { Accept: 'application/json' } });
                        if (! r.ok) return;
                        const d = await r.json();
                        if (d.unread > this.unread) { this.ringing = true; setTimeout(() => this.ringing = false, 1600); }
                        this.items = d.items; this.unread = d.unread;
                    } catch (e) {}
                },
                readAll() {
                    this.unread = 0; this.items = this.items.map(n => ({ ...n, unread: false }));
                    fetch(readAllUrl, { method: 'POST', headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '', Accept: 'application/json' } });
                },
            };
        }
    </script>
    <style>
        .nav-bell.is-ringing svg { animation: nav-bell-ring 1.4s ease-in-out; transform-origin: 50% 10%; }
        @keyframes nav-bell-ring { 0%, 100% { transform: rotate(0); } 15% { transform: rotate(16deg); } 30% { transform: rotate(-14deg); } 45% { transform: rotate(10deg); } 60% { transform: rotate(-6deg); } 75% { transform: rotate(3deg); } }
        @media (prefers-reduced-motion: reduce) { .nav-bell.is-ringing svg { animation: none; } }
    </style>
    @endif
