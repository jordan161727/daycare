@extends('layouts.app')
@section('title', 'Teacher Attendance')
@section('content')
<x-old-browser-banner />
<x-alert-styles />
{{--
    The door screen, as a grid.

    Four lines per child — in, the check taken then, out, the check taken then
    — and a column per weekday, the same shape as the month sheet and the paper
    form behind it. What is different here is that today's column takes a
    press: an empty cell checks the child in, a time checks them out, and a
    chip sets or corrects the code.

    The other columns are context and nothing else. Somebody at the door
    glances left to see whether this child came yesterday; they do not record
    yesterday from here, because a check typed into a day already gone is one
    nobody performed.
--}}
@php($cell = 'border border-slate-200 dark:border-white/10')

{{-- One click handler on the root for the sheet's four hundred cells, the way
     the register does it, rather than a listener attached in init() — see
     onRootClick(). --}}
<div x-data="checkInGrid()" @click="onRootClick($event)" @comment-added.window="onCommentAdded($event.detail)">

    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <h1 class="text-xl font-bold tracking-tight">Teacher Attendance</h1>

        @php($isPast = $date !== $today)
        @php($dayLabel = \Illuminate\Support\Carbon::parse($date)->format('l, M j'))

        {{-- The day, as a stepper: a school day back, the day itself (press
             it for a calendar), a school day forward, and never past today.
             Anybody may look back (20 Oct 2026): a day already gone opens
             read-only, for reading that day's comments — Friday's, on
             Monday. A new day is a new page, so the choice is in the
             address and a bookmark to it stays put. --}}
        {{-- The day, as the register's week control: one joined pill — a day
             back, the day itself (press it for the calendar), a day forward —
             and beside it "Today", lit when this is today and the way back
             when it is not. Drawn SVG arrows, not the ‹ › characters, for the
             same reason the register has them: the characters come out at
             whatever weight the tablet's font gives them. --}}
        <div class="flex items-center gap-2" role="group" aria-label="Day" data-day-stepper>
            <div class="flex items-center rounded-full border border-slate-200 bg-white dark:border-white/10 dark:bg-slate-800">
                <a href="{{ route('check-in.index', ['date' => $prevDay]) }}" :href="dayHref(@js($prevDay))" class="grid h-9 w-9 place-items-center rounded-l-full text-slate-400 transition hover:bg-slate-50 hover:text-slate-900 dark:hover:bg-white/10 dark:hover:text-white" title="{{ \Illuminate\Support\Carbon::parse($prevDay)->format('D, M j') }}" aria-label="Previous school day" data-day-prev>
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                </a>
            <div x-data="dayPicker()" @keydown.escape.window="open = false" @scroll.window="open && place()" @resize.window="open && place()" class="contents" data-day-picker>
                <button type="button" x-ref="trigger" @click.stop="toggle()" :aria-expanded="open" aria-haspopup="dialog"
                        class="flex h-9 items-center gap-1.5 border-x border-slate-200 px-3 text-xs font-semibold tabular-nums transition hover:bg-slate-50 dark:border-white/10 dark:hover:bg-white/10 {{ $isPast ? 'text-sky-700 dark:text-sky-300' : '' }}"
                        title="Pick a day" data-day-pill>
                    <svg class="h-3.5 w-3.5 text-slate-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                    {{ $dayLabel }}
                    <span class="sr-only">Choose a day</span>
                </button>

                <template x-teleport="body">
                    <div x-show="open" x-cloak x-transition.opacity.duration.120ms @click.outside="open = false" :style="`top: ${y}px; left: ${x}px`" role="dialog" aria-label="Pick a day" class="fixed z-50 w-[19rem] rounded-2xl border border-slate-200 bg-white p-3 shadow-xl dark:border-white/10 dark:bg-slate-900">
                        <div class="flex items-center justify-between px-1">
                            <button type="button" @click="step(-1)" class="grid h-7 w-7 place-items-center rounded-lg text-slate-400 transition hover:bg-slate-100 hover:text-slate-900 dark:hover:bg-white/10 dark:hover:text-white" aria-label="Previous month">
                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                            </button>
                            <span class="text-sm font-bold text-slate-900 dark:text-white" x-text="monthLabel"></span>
                            <button type="button" @click="step(1)" class="grid h-7 w-7 place-items-center rounded-lg text-slate-400 transition hover:bg-slate-100 hover:text-slate-900 dark:hover:bg-white/10 dark:hover:text-white" aria-label="Next month">
                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                            </button>
                        </div>

                        <div class="mt-2 grid grid-cols-7 text-center text-[0.7333rem] font-semibold text-slate-400">
                            <template x-for="(name, index) in ['S','M','T','W','T','F','S']" :key="index"><span x-text="name" class="py-1"></span></template>
                        </div>

                        <div class="grid grid-cols-7 gap-y-0.5" @mouseleave="hover = null">
                            <template x-for="cell in cells" :key="cell.key">
                                <button type="button"
                                        :disabled="cell.future"
                                        @mouseenter="hover = cell.key"
                                        @focus="hover = cell.key"
                                        @click="go(cell.key, dayHref(cell.key))"
                                        :class="[
                                            lit(cell) ? 'bg-sky-100 text-sky-800 dark:bg-sky-400/20 dark:text-sky-200' : 'text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-white/10',
                                            cell.outside ? 'opacity-40' : '',
                                            cell.future ? 'cursor-not-allowed opacity-25 hover:bg-transparent' : '',
                                            cell.today ? 'font-bold underline decoration-2 underline-offset-2' : 'font-semibold',
                                        ]"
                                        class="mx-auto h-8 w-8 rounded-full text-xs tabular-nums transition"
                                        x-text="cell.day"></button>
                            </template>
                        </div>

                        <div class="mt-2 flex items-center justify-between border-t border-slate-200/70 pt-2 text-xs dark:border-white/10">
                            <button type="button" @click="go(today, dayHref(today))" class="font-semibold text-sky-700 transition hover:underline dark:text-sky-300">Jump to today</button>
                            <span class="font-medium text-slate-500 dark:text-slate-400" x-text="label(hover || current)"></span>
                        </div>
                    </div>
                </template>
            </div>
                @if($nextDay)
                    <a href="{{ route('check-in.index', ['date' => $nextDay]) }}" :href="dayHref(@js($nextDay))" class="grid h-9 w-9 place-items-center rounded-r-full text-slate-400 transition hover:bg-slate-50 hover:text-slate-900 dark:hover:bg-white/10 dark:hover:text-white" title="{{ \Illuminate\Support\Carbon::parse($nextDay)->format('D, M j') }}" aria-label="Next school day" data-day-next>
                        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                    </a>
                @else
                    {{-- Nothing after today: the arrow stays, so the control keeps its shape, but it is off. --}}
                    <span class="grid h-9 w-9 place-items-center rounded-r-full text-slate-300 dark:text-slate-600" aria-hidden="true" data-day-next-off>
                        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                    </span>
                @endif
            </div>
            {{-- Beside the day, always: on a day gone it is the way back, and on
                 today it is the label that says the day beside it is today rather
                 than one stepped to and forgotten. --}}
            @if($isPast)
                <a href="{{ route('check-in.index') }}" :href="dayHref(today)" class="flex items-center gap-1.5 rounded-full bg-sky-100 px-4 py-2 text-xs font-semibold text-sky-700 transition hover:bg-sky-200 dark:bg-sky-400/15 dark:text-sky-300 dark:hover:bg-sky-400/25" data-back-to-today>
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-1"/></svg>
                    Today
                </a>
            @else
                <span class="rounded-full bg-sky-100 px-4 py-2 text-xs font-semibold text-sky-700 dark:bg-sky-400/15 dark:text-sky-300" aria-current="date" data-today-chip>Today</span>
            @endif
        </div>

        {{-- No Week/Month tabs here, at the centre's request: this screen is
             today's roster and nothing else on the face of it. The four-line
             sheet is still rendered below and still opens by address
             (?view=sheet, with ?span=week|month) — the register and the
             month sheet are where the week and the month are read. --}}

        <div class="relative ml-auto">
            <span class="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 text-sm" aria-hidden="true">🔍</span>
            <label class="sr-only" for="check-in-search">Search</label>
            {{-- Escape clears the box too — the key a hand reaches for to get
                 out of anything. --}}
            <input id="check-in-search" x-ref="checkInSearch" x-model="search" @keydown.escape="search = ''" placeholder="Search name or LAN"
                   class="w-48 rounded-lg border border-slate-200 bg-white py-1 pl-8 pr-7 text-xs transition focus:ring-2 focus:ring-indigo-500 dark:border-white/10 dark:bg-slate-800">
            {{-- The way out of a search: one press, rather than backspacing a
                 name away. Only there while there is something to clear. A
                 bare ×, no disc behind it. --}}
            <button type="button" x-show="search" x-cloak @click="search = ''; $refs.checkInSearch?.focus()"
                    class="absolute right-1.5 top-1/2 grid h-5 w-5 -translate-y-1/2 place-items-center text-base leading-none text-slate-400 transition hover:text-slate-700 dark:hover:text-slate-200"
                    aria-label="Clear search">×</button>
        </div>

        {{-- The month this day is in, as the paper form: a workbook, a sheet
             per room, four lines a child, a column a day, the totals along
             the foot. Live or Edit, whoever is at the door: the cards are the
             door's reading of the room, and the file is what it hands to the
             office. The same button the register's Card view carries. --}}
        @php($exportMonth = \Illuminate\Support\Carbon::parse($date))
        <a href="{{ route('attendance.month-sheet.export', ['month' => $exportMonth->month, 'year' => $exportMonth->year, 't' => now()->timestamp]) }}"
           class="inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-slate-200 px-2.5 py-1 text-xs font-semibold text-slate-700 transition hover:bg-slate-100 dark:border-white/10 dark:text-slate-200 dark:hover:bg-white/10"
           title="{{ $exportMonth->format('F Y') }} as the paper sheet — a workbook, a sheet per room">Export</a>

        {{-- Parked (Jordan, 26 Oct 2026): the Comments link is off the page
             for now; the log stays live at its address. Flip to @if(true)
             to bring it back. --}}
@if(false)
        {{-- The comments log: every note of a day across every child, with
             its own export. Beside the sheet's export, where the office
             looks for a file. Opens on the day being looked at. --}}
        <a href="{{ route('comments.index', $isPast ? ['date' => $date] : []) }}"
           class="inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-slate-200 px-2.5 py-1 text-xs font-semibold text-slate-700 transition hover:bg-slate-100 dark:border-white/10 dark:text-slate-200 dark:hover:bg-white/10"
           data-comments-log-link>
            <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 016.5 3h11A2.5 2.5 0 0120 5.5v8a2.5 2.5 0 01-2.5 2.5H10l-5 4v-4H6.5A2.5 2.5 0 014 13.5v-8z"/></svg>
            Comments
        </a>
@endif

@if($canAmend)
            {{-- Edit unlocks the days already gone, so a check nobody
                 recorded at the time can be put right. A mode rather than a
                 permanent state: the screen somebody stands in front of all
                 day offers today and nothing else, because the commonest
                 mistake on a thirty-column grid is the column next to the
                 one you meant. On a past day the switch reads "Read only"
                 until it is thrown — a past day is for reading first. --}}
            <div class="att-mode" :data-edit="editing ? 'true' : 'false'">
                <button type="button" role="switch" class="att-switch" :aria-checked="editing ? 'true' : 'false'" :aria-label="editing ? 'Edit mode' : (day === today ? 'Live mode' : 'Read only')" @click="editing = ! editing; closePicker()">
                    <span class="att-knob" x-html="editing ? icons.edit : icons.lock"></span>
                </button>
                <span class="att-mode-name" x-text="editing ? 'Edit mode' : (day === today ? 'Live mode' : 'Read only')"></span>
            </div>
        @endif

        {{-- No ⋯ view menu here, at the client's ask. This screen is the
             cards and nothing else; the week sheet is the register's, under
             Director Attendance. --}}
    </div>

    @if($isPast)
        {{-- A day already gone is read, not lived: the bar says so, and the
             clock and live mode are off under it. A director's Edit switch
             takes the bar away and brings the corrections back. --}}
        <div x-show="! editing" class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl bg-[#E7E9F0] px-4 py-3 text-sm text-[#1C2130] dark:bg-white/10 dark:text-slate-100" role="note" data-read-only-bar>
            <svg class="size-4 shrink-0 text-[#5F6676] dark:text-slate-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 018 0v4"/></svg>
            <span><b>Viewing {{ $dayLabel }} — read only.</b> Clock in/out and live mode are off. Tap a child to read that day's comment.</span>
        </div>
    @endif

    {{-- The sheet: four lines a child, a column a day. The other tab, reached
         by address (?view=sheet). Its markup is in the page whatever the tab,
         so switching to it costs no request, but its table is only built
         into the document while it is the view — see the x-if below. --}}
    <div x-show="view === 'sheet'" x-cloak>
    <div class="mt-3 flex flex-wrap items-center gap-2">
        <button type="button" @click="pickRoom('')"
                :class="room === '' ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-900' : 'border border-slate-200 text-slate-600 hover:bg-slate-100 dark:border-white/10 dark:text-slate-300 dark:hover:bg-white/10'"
                class="shrink-0 rounded-full px-3 py-1 text-xs font-semibold transition">
            All <span x-text="counts.in"></span>/{{ $stats['enrolled'] }}
        </button>

        @foreach($roomChips as $chip)
            <button type="button" @click="pickRoom(@js($chip['room']))"
                    :class="room === @js($chip['room']) ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-900' : 'border border-slate-200 text-slate-600 hover:bg-slate-100 dark:border-white/10 dark:text-slate-300 dark:hover:bg-white/10'"
                    class="shrink-0 rounded-full px-3 py-1 text-xs font-semibold transition">
                <span aria-hidden="true">{{ $chip['animal'] }}</span>
                {{ $chip['room'] }}
                <span class="font-normal text-slate-500 dark:text-slate-400" x-text="roomCount(@js($chip['room'])) + '/{{ $chip['total'] }}'"></span>
            </button>
        @endforeach

        <p class="ml-auto flex flex-wrap items-center gap-3 text-sm">
            <span><b>{{ $stats['enrolled'] }}</b> enrolled</span>
            <span class="text-emerald-600 dark:text-emerald-400"><b x-text="counts.in"></b> in</span>
            {{-- The number somebody is actually chasing at half past eight:
                 booked today and not here yet. "Not in" counts the whole
                 roll, most of whom were never coming. --}}
            <span x-show="awaited > 0" x-cloak class="text-sky-600 dark:text-sky-400"><b x-text="awaited">{{ $stats['awaited'] }}</b> awaited</span>
            <span x-show="counts.sick > 0" x-cloak class="text-amber-600 dark:text-amber-400"><b x-text="counts.sick"></b> sick</span>
            <span class="text-rose-600 dark:text-rose-400"><b x-text="{{ $stats['enrolled'] }} - counts.in"></b> not in</span>
        </p>
    </div>

    {{-- Built only while the sheet is on screen (QA, page weight, 12 Nov
         2026). It was a few thousand cells, each its own x-html, created and
         evaluated on every load of a page that opens on the cards and has no
         tab to the sheet — most of the page's 1.7 MB and of its seven
         thousand elements. Now a child is four short lines, the day columns
         are drawn from sheetDays in the script, and none of it is in the
         document until ?view=sheet asks for it. --}}
    <template x-if="view === 'sheet'">
    <div class="glass-card mt-3 overflow-x-auto rounded-2xl">
        <table class="att-grid-table w-max table-fixed border-collapse">
            <thead>
                <tr>
                    <th scope="col" class="{{ $cell }} att-name-col sticky left-0 z-10 bg-white text-left text-[0.7333rem] font-semibold uppercase tracking-wide text-slate-500 dark:bg-night-900 dark:text-slate-400">Student</th>
                    <th scope="col" class="{{ $cell }} att-line-col bg-slate-50 py-3 dark:bg-white/5"><span class="sr-only">Line</span></th>
                    @foreach($days as $day)
                        {{-- Today is the column being worked in, so it is picked
                             out of the five rather than counted along to. --}}
                        <th scope="col" @class([
                            $cell,
                            'att-day-col px-1 py-2 text-center font-semibold',
                            'bg-sky-50 text-sky-800 dark:bg-sky-500/10 dark:text-sky-200' => $day->toDateString() === $today,
                            'bg-slate-100 text-slate-400 dark:bg-slate-800 dark:text-slate-500' => $day->toDateString() !== $today && $day->isWeekend(),
                            'text-slate-600 dark:text-slate-300' => $day->toDateString() !== $today && ! $day->isWeekend(),
                        ])>
                            <span class="block text-[0.6667rem] uppercase">{{ strtoupper(substr($day->format('D'), 0, 2)) }}</span>
                            <span class="block text-sm">{{ $day->day }}</span>
                        </th>
                    @endforeach
                </tr>
            </thead>

            {{-- Every cell is drawn by Alpine: today's because it always
                 takes a press, and the rest because Edit lets them take one
                 too. Either way a save has to change what is on screen
                 without a reload. One line of markup a child, no
                 indentation: it is repeated a hundred times. --}}
            @php($lines = [['IN', 'in', 'false'], ['health', 'in_code', 'true'], ['OUT', 'out', 'false'], ['health', 'out_code', 'true']])
            @foreach($rows as $row)
<tbody x-show="shows(@js($row['room']), @js($row['name'].' '.$row['lan']))">@foreach($lines as $index => [$label, $key, $isCode])<tr>@if($index === 0)<th scope="rowgroup" rowspan="4" class="{{ $cell }} att-name-col sticky left-0 z-10 bg-white text-left align-middle dark:bg-night-900"><span class="block text-[0.7333rem] font-bold leading-tight">{{ $row['name'] }}</span><span class="mt-0.5 block text-[0.6667rem] font-normal text-slate-500 dark:text-slate-400"><span aria-hidden="true">{{ $row['animal'] }}</span> {{ $row['room'] }} · {{ $row['lan'] }}</span></th>@endif<td class="{{ $cell }} att-line-col bg-slate-50 py-1 text-center text-[0.6rem] font-semibold tracking-wide text-slate-400 dark:bg-white/5">{{ $label }}</td><template x-for="d in sheetDays" :key="d"><td :class="sheetTd(d)"><span x-html="cell({{ $row['id'] }}, d, '{{ $key }}', {{ $isCode }})"></span></td></template></tr>@endforeach</tbody>
            @endforeach
        </table>
    </div>
    </template>

    <p class="mt-3 text-xs text-slate-500 dark:text-slate-400">
        Today's column takes a press: an empty <b>IN</b> checks the child in, a time on <b>OUT</b> checks them out, and a chip sets or corrects the code.
        @if($canAmend)
            Earlier days are read-only until you switch <b>Edit mode</b> on, above; in Edit a past day takes a symptom code but not a time &mdash; times are corrected on the <a href="{{ route('attendance.index') }}" class="underline underline-offset-2">attendance register</a>, which records who changed them.
        @else
            Earlier days are read-only here &mdash; a director can correct them, or they can be put right on the <a href="{{ route('attendance.index') }}" class="underline underline-offset-2">attendance register</a>.
        @endif
    </p>
    </div>

    {{-- ============================================================
         The roster: today, one card a child.

         What the screen opens on. A row of room pills with who is in over
         who is enrolled, a card a child with their face, their room and
         whether they are here, and a panel beside it with the day's totals.
         Press a card and a small dialog takes the health code and clocks
         the child in or out — the same two endpoints the sheet uses, so a
         card and a cell can never disagree about a child.

         Drawn from the same rows as the sheet, and every count on it is
         worked out from those rows rather than carried as a running total,
         so it cannot drift from the cards under it.
         ============================================================ --}}
    <div x-show="view === 'today'" class="mt-4">
        {{-- Room pills: who is in, over who is enrolled. --}}
        <div class="flex flex-wrap gap-2" role="group" aria-label="Filter children by room">
            <button type="button" @click="pickRoom('')" :aria-pressed="room === '' ? 'true' : 'false'"
                    :class="room === '' ? 'bg-indigo-600 text-white' : 'border border-slate-200 bg-white text-slate-600 hover:bg-slate-50 dark:border-white/10 dark:bg-night-900 dark:text-slate-300 dark:hover:bg-white/10'"
                    class="rounded-full px-3.5 py-1.5 text-sm font-semibold transition">
                All <span class="ml-1.5 opacity-70 tabular-nums" x-text="tally('').in + '/' + tally('').total"></span>
            </button>
            <template x-for="chip in rooms" :key="chip.room">
                <button type="button" @click="pickRoom(chip.room)" :aria-pressed="room === chip.room ? 'true' : 'false'"
                        :class="room === chip.room ? 'bg-indigo-600 text-white' : 'border border-slate-200 bg-white text-slate-600 hover:bg-slate-50 dark:border-white/10 dark:bg-night-900 dark:text-slate-300 dark:hover:bg-white/10'"
                        class="rounded-full px-3.5 py-1.5 text-sm font-semibold transition">
                    <span x-text="chip.animal" aria-hidden="true"></span>
                    <span class="ml-1" x-text="chip.room"></span>
                    <span class="ml-1.5 opacity-70 tabular-nums" x-text="tally(chip.room).in + '/' + tally(chip.room).total"></span>
                </button>
            </template>

            {{-- The sync (11 Dec 2026): when this screen last caught up with
                 the other devices, and a plain word when it cannot. --}}
            <span class="ml-auto self-center text-xs tabular-nums" data-sync-status x-cloak x-show="syncedAt || syncFailed"
                  :class="syncFailed ? 'font-semibold text-amber-600 dark:text-amber-400' : 'text-slate-400 dark:text-slate-500'"
                  x-text="syncFailed ? 'Not connected — counts as of ' + syncLabel() : 'Live · updated ' + syncLabel()"></span>

            {{-- Parked (Jordan, 26 Oct 2026): the "With comments only"
                 chip is off the page for now; the filter's state stays in
                 the script. Flip to @if(true) to bring it back. --}}
@if(false)
            {{-- Only the children with something written on the day: the
                 chip that finds Friday's notes on Monday. --}}
            <button type="button" @click="withComments = ! withComments" :aria-pressed="withComments ? 'true' : 'false'"
                    :class="withComments ? 'border-transparent bg-[#DCEBFA] text-[#1B5E91] dark:bg-sky-500/20 dark:text-sky-100' : 'border-[#CFD3DE] bg-white text-[#5F6676] hover:bg-[#F2F4F9] dark:border-white/10 dark:bg-night-900 dark:text-slate-300 dark:hover:bg-white/10'"
                    class="ml-auto inline-flex min-h-11 items-center gap-1.5 rounded-full border px-3.5 text-sm font-semibold transition" data-with-comments>
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 016.5 3h11A2.5 2.5 0 0120 5.5v8a2.5 2.5 0 01-2.5 2.5H10l-5 4v-4H6.5A2.5 2.5 0 014 13.5v-8z"/></svg>
                With comments only
                <span class="opacity-70 tabular-nums" x-text="withCommentsCount()"></span>
            </button>
@endif
        </div>

        <div class="mt-4 grid gap-5 lg:grid-cols-[minmax(0,1fr)_18rem] lg:items-start">
            {{-- The cards. --}}
            <section class="glass-card rounded-2xl">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200/70 px-5 py-4 dark:border-white/10">
                    <h2 class="text-base font-bold">
                        <span x-text="room === '' ? 'All children' : room"></span>
                        <span class="ml-2 text-sm font-normal text-slate-500 dark:text-slate-400" x-text="childCount(cards.length)"></span>
                    </h2>
                    <p class="flex items-center gap-4 text-xs text-slate-500 dark:text-slate-400">
                        <span class="flex items-center gap-1.5"><span class="h-2 w-2 rounded-full bg-emerald-500" aria-hidden="true"></span> <span x-text="day === today ? 'On premises' : 'Attended'"></span></span>
                        <span class="flex items-center gap-1.5"><span class="h-2 w-2 rounded-full border border-slate-400" aria-hidden="true"></span> <span x-text="day === today ? 'Currently out' : 'Absent'"></span></span>
                    </p>
                </div>

                {{-- What is on screen before the cards are: ten breathing
                     outlines in the cards' own grid. Plain HTML, shown by
                     default and hidden the moment the component mounts, so
                     the first thing a teacher sees on a slow tablet is a room
                     filling in rather than an empty panel. The real grid is
                     cloaked until then, so the two never show together. --}}
                <div x-show="false" data-cards-loading aria-hidden="true" class="grid grid-cols-2 gap-3 p-4 sm:grid-cols-3 md:grid-cols-4 desktop:grid-cols-5">
                    @for($i = 0; $i < 10; $i++)
                        <div class="animate-pulse px-2 py-4 text-center">
                            <div class="mx-auto h-24 w-24 rounded-full bg-slate-200 dark:bg-white/10"></div>
                            <div class="mx-auto mt-4 h-3 w-24 rounded bg-slate-200 dark:bg-white/10"></div>
                            <div class="mx-auto mt-2 h-2.5 w-14 rounded bg-slate-100 dark:bg-white/5"></div>
                        </div>
                    @endfor
                </div>

                {{-- Five across only on a genuinely wide screen: this theme has
                     no 2xl breakpoint, and `desktop` is its word for one. --}}
                <div x-cloak class="grid grid-cols-2 gap-3 p-4 sm:grid-cols-3 md:grid-cols-4 desktop:grid-cols-5">
                    {{-- `card`, not `child`. The dialog below is opened by writing
                         the component's `child`, and Alpine writes to the nearest
                         scope that owns the name — so a loop variable also called
                         `child` would swallow the assignment, and the dialog would
                         never open. It did exactly that once. --}}
                    <template x-for="card in cards" :key="card.id">
                        <button type="button" @click="openChild(card.id)"
                                class="group rounded-2xl border border-transparent px-2 py-4 text-center transition hover:-translate-y-0.5 hover:border-indigo-200 hover:bg-indigo-50/40 focus-visible:ring-2 focus-visible:ring-indigo-500 dark:hover:border-indigo-500/30 dark:hover:bg-indigo-500/10"
                                :data-presence="isIn(card) ? 'in' : (isOut(card) ? 'out' : 'absent')"
                                :aria-label="card.display + ', ' + card.room + ', ' + (isIn(card) ? 'on premises' : (missingOut(card) ? 'missing sign-out' : 'currently out')) + '. Open attendance.'">
                            {{-- Faded until the child is here, so the faces in colour
                                 are the ones in the building; a pill says so under
                                 the face, and a grey one once they have gone. --}}
                            <span class="relative mx-auto block h-24 w-24 transition"
                                  :class="isIn(card) ? '' : 'opacity-40 grayscale group-hover:opacity-70 group-hover:grayscale-0'">
                                <span class="block h-24 w-24 overflow-hidden rounded-full ring-4 ring-white dark:ring-night-900"
                                      :class="isIn(card) ? 'outline outline-[3px] outline-emerald-500' : 'outline outline-2 outline-slate-200 dark:outline-white/10'"
                                      x-html="card.avatar"></span>
                                <span x-show="isIn(card)" x-cloak class="absolute -bottom-2 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-full bg-teal-500 px-2.5 py-0.5 text-[0.6875rem] font-semibold text-white shadow-sm ring-2 ring-white dark:ring-night-900" aria-hidden="true">Checked in</span>
                                <span x-show="isOut(card)" x-cloak class="absolute -bottom-2 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-full bg-slate-500 dark:bg-slate-600 px-2.5 py-0.5 text-[0.6875rem] font-semibold text-white shadow-sm ring-2 ring-white dark:ring-night-900" aria-hidden="true">Checked out</span>
                                {{-- A day gone with an arrival and no clock-out: not
                                     "Checked in" — nobody is still here on a day
                                     already over — but a sign-out that was never
                                     recorded, flagged so it gets put right (QA #7,
                                     12 Nov 2026). The dialog says how. --}}
                                <span x-show="missingOut(card)" x-cloak data-missing-sign-out class="absolute -bottom-2 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-full bg-amber-500 px-2.5 py-0.5 text-[0.6875rem] font-semibold text-white shadow-sm ring-2 ring-white dark:ring-night-900" aria-hidden="true">Missing sign-out</span>
                                {{-- Notes on the day: a count at the shoulder, so a card
                                     with something written on it is told from one without. --}}
                                <span x-show="commentCount(card) > 0" x-cloak data-comment-badge
                                      class="absolute -right-2 -top-1 inline-flex items-center gap-1 rounded-full bg-[#DCEBFA] px-2 py-0.5 text-xs font-semibold text-[#1B5E91] shadow-sm ring-2 ring-white dark:bg-sky-500/25 dark:text-sky-100 dark:ring-night-900"
                                      :aria-label="commentCount(card) + ' comment' + (commentCount(card) === 1 ? '' : 's') + (day === today ? ' today' : ' that day')">
                                    <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 016.5 3h11A2.5 2.5 0 0120 5.5v8a2.5 2.5 0 01-2.5 2.5H10l-5 4v-4H6.5A2.5 2.5 0 014 13.5v-8z"/></svg>
                                    <span x-text="commentCount(card)"></span>
                                </span>
                            </span>
                            <span class="mt-3 block truncate text-[0.9333rem] font-semibold transition" :class="isIn(card) ? '' : 'text-slate-600 dark:text-slate-300'" x-text="card.display"></span>
                            <span class="mt-0.5 block text-xs text-slate-500 dark:text-slate-400" x-text="card.room"></span>
                            <span class="mt-2 block text-xs" :class="isIn(card) ? 'font-semibold text-emerald-700 dark:text-emerald-300' : (missingOut(card) ? 'font-semibold text-amber-700 dark:text-amber-300' : (isOut(card) ? 'text-slate-600 dark:text-slate-300' : 'text-slate-500 dark:text-slate-400'))" x-text="stateOf(card)"></span>
                        </button>
                    </template>
                    <p x-show="cards.length === 0" x-cloak class="col-span-full py-12 text-center text-sm text-slate-500 dark:text-slate-400">No children match.</p>
                </div>

                <p class="border-t border-slate-200/70 px-5 py-3 text-xs text-slate-500 dark:border-white/10 dark:text-slate-400"
                   x-text="readOnly() ? 'Tap a child to read that day\'s comments.' : 'Select a child to record a health code and clock them in or out.'"></p>
            </section>

            {{-- The day, at a glance. --}}
            <aside class="glass-card rounded-2xl p-5 lg:sticky lg:top-4" :aria-label="dayWord() + ' at a glance'">
                <p class="text-[0.6667rem] font-bold uppercase tracking-[0.15em] text-slate-500 dark:text-slate-400" x-text="day === today ? 'Live overview' : 'Day in review'"></p>
                {{-- "Today at a glance", or "Friday at a glance" on a day gone. --}}
                <h2 class="mt-1 text-lg font-bold" x-text="room === '' ? dayWord() + ' at a glance' : room + (day === today ? ' today' : ' on ' + dayWord())"></h2>

                {{-- On a day gone nobody is "currently" anything: the tiles
                     say who attended and who did not. --}}
                <dl class="mt-4 grid grid-cols-2 gap-2.5">
                    <div class="rounded-xl bg-emerald-50 px-3 py-3.5 dark:bg-emerald-500/10">
                        <dd class="text-3xl font-bold tabular-nums text-emerald-700 dark:text-emerald-300" x-text="tally(room).in"></dd>
                        <dt class="mt-0.5 text-xs text-emerald-800/80 dark:text-emerald-200/80" x-text="day === today ? 'Currently in' : 'Attended'"></dt>
                    </div>
                    <div class="rounded-xl bg-slate-100 px-3 py-3.5 dark:bg-white/5">
                        <dd class="text-3xl font-bold tabular-nums" x-text="tally(room).total - tally(room).in"></dd>
                        <dt class="mt-0.5 text-xs text-slate-500 dark:text-slate-400" x-text="day === today ? 'Currently out' : 'Absent'"></dt>
                    </div>
                </dl>

                <div class="mt-4 h-1.5 overflow-hidden rounded-full bg-slate-100 dark:bg-white/10" aria-hidden="true">
                    <div class="h-full rounded-full bg-emerald-500 transition-all" :style="'width:' + (tally(room).total ? tally(room).in / tally(room).total * 100 : 0) + '%'"></div>
                </div>
                <p class="mt-2 text-xs text-slate-500 dark:text-slate-400"><span x-text="tally(room).in"></span> of <span x-text="childCount(tally(room).total)"></span> <span x-text="day === today ? 'on premises' : 'attended'"></span></p>

                <div class="mt-5 border-t border-slate-200/70 pt-4 dark:border-white/10">
                    <h3 class="text-sm font-bold">Across all classrooms</h3>
                    <ul class="mt-2 space-y-2.5">
                        <template x-for="chip in rooms" :key="'sum-' + chip.room">
                            <li class="flex items-center justify-between text-sm text-slate-600 dark:text-slate-300">
                                <span><span x-text="chip.animal" aria-hidden="true"></span> <span class="ml-1" x-text="chip.room"></span></span>
                                <span class="tabular-nums"><b class="text-slate-900 dark:text-white" x-text="tally(chip.room).in"></b> <span class="text-xs text-slate-400" x-text="'/ ' + tally(chip.room).total + (day === today ? ' in' : ' attended')"></span></span>
                            </li>
                        </template>
                    </ul>
                </div>

                {{-- The day's latest comments, across every child: the five
                     newest, each a press away from the child's dialog on its
                     Past comments tab, and a link to the whole log. --}}
                <div class="mt-5 border-t border-[#E7E9F0] pt-4 dark:border-white/10" data-latest-comments>
                    <div class="flex items-baseline justify-between gap-3">
                        <h3 class="text-[17px] font-bold leading-6">Latest comments</h3>
                        <span class="text-[13px] leading-[18px] text-[#5F6676] dark:text-slate-400" x-text="latestComments().length + (day === today ? ' today' : ' on ' + dayWord())"></span>
                    </div>
                    <p x-show="latestComments().length === 0" class="mt-2 text-[13px] leading-[18px] text-[#5F6676] dark:text-slate-400" x-text="day === today ? 'Nothing written yet today.' : 'No comments were written that day.'"></p>
                    <ul class="mt-2.5 space-y-2" x-show="latestComments().length > 0">
                        <template x-for="c in latestComments().slice(0, 5)" :key="'latest-' + c.id">
                            <li>
                                <button type="button" @click="openPast(c.child_id, c.date, c.id)"
                                        class="block w-full rounded-xl border border-[#E7E9F0] bg-white px-3 py-2.5 text-left transition hover:bg-[#F2F4F9] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#1B5E91] dark:border-white/10 dark:bg-night-800 dark:hover:bg-white/10" data-latest-comment>
                                    <span class="flex items-baseline justify-between gap-3">
                                        <span class="truncate text-[15px] font-semibold leading-[22px] text-[#4C5A9E] dark:text-indigo-300" x-text="c.child"></span>
                                        <span class="shrink-0 text-[13px] leading-[18px] tabular-nums text-[#5F6676] dark:text-slate-400" x-text="c.time"></span>
                                    </span>
                                    <span class="mt-0.5 line-clamp-2 block text-[13px] leading-[18px] text-[#1C2130] dark:text-slate-200" x-text="c.body"></span>
                                </button>
                            </li>
                        </template>
                    </ul>
                    <a x-show="latestComments().length > 0" :href="logUrl + '?date=' + day"
                       class="mt-3 inline-flex min-h-11 items-center text-[15px] font-semibold leading-[22px] text-[#4C5A9E] hover:underline dark:text-indigo-300" data-see-all-comments
                       x-text="'See all ' + latestComments().length + ' comment' + (latestComments().length === 1 ? '' : 's') + ' from ' + dayWord() + ' →'"></a>
                </div>
            </aside>
        </div>
    </div>

    {{-- The card's dialog: the health code, and the clock. --}}
    {{-- Driven by a flag, not by the child being null: Alpine re-evaluates the
         bindings inside an x-if on the way to removing them, and against a null
         child every one of them threw. The child stays; the flag closes it. --}}
    <template x-if="dialogOpen && child">
        <div class="fixed inset-0 z-50 grid place-items-center sm:p-6" role="dialog" aria-modal="true" :aria-labelledby="'child-name-' + child.id" @keydown.escape.window="closeChild()">
            <div class="absolute inset-0 bg-slate-900/40 backdrop-blur-[2px]" @click="closeChild()" aria-hidden="true"></div>

            {{-- Sized to the screen: a full-screen sheet on a phone, 560px on
                 a tablet or wider, and never taller than the viewport — the
                 card scrolls inside itself on a long day (several entries,
                 the composer open, a few comments) so the Clock out button
                 is always reachable. --}}
            <div class="glass-card relative flex h-dvh max-h-dvh w-full max-w-none flex-col overflow-y-auto overscroll-contain rounded-none p-5 pt-6 text-center sm:h-auto sm:max-h-[calc(100dvh-3rem)] sm:max-w-[560px] sm:rounded-[20px] sm:p-8" data-card-dialog x-ref="cardDialog">
                <button type="button" @click="closeChild()" class="absolute right-4 top-4 grid h-10 w-10 place-items-center rounded-full bg-slate-100 text-lg text-slate-500 hover:bg-slate-200 dark:bg-white/10 dark:hover:bg-white/20 sm:right-5 sm:top-5" aria-label="Close">×</button>

                <span class="mx-auto block h-28 w-28 shrink-0 overflow-hidden rounded-full outline outline-[3px]" :class="isIn(child) ? 'outline-emerald-500' : 'outline-slate-200 dark:outline-white/10'" x-html="child.avatar.replace('h-24 w-24', 'h-28 w-28')"></span>
                <h2 class="mt-4 text-2xl font-bold" :id="'child-name-' + child.id" x-text="child.display"></h2>
                <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400" x-text="child.room + ' · ' + child.lan"></p>

                {{-- A morning and an afternoon, where the room books them: each
                     is its own row on the register, clocked in and out on its
                     own. The dialog opens on the one that is still to do. --}}
                {{-- A School Age child has an AM and a PM, and the dialog says
                     so — "AM" and "PM", not "morning" and "afternoon". Each
                     block lists whatever clock-ins and clock-outs it has, the
                     client's words: nothing more when there is one pair, every
                     pair when the child left and came back. The chosen block
                     is outlined and takes the button; a block in progress is
                     green; a finished one is quiet with a tick. --}}
                <template x-if="sessionsOf(child).length > 1">
                    <div class="mt-4 grid grid-cols-2 gap-2 text-left" aria-label="AM or PM">
                        <template x-for="s in sessionsOf(child)" :key="'session-' + s">
                            {{-- The other half of the day is switched off: from
                                 noon only the PM clocks in and out, before it
                                 only the AM. Its entries still read. --}}
                            <button type="button" data-session @click="pickSession(s)" :aria-pressed="session === s"
                                    :disabled="blockDisabled(child, s)"
                                    :title="blockDisabled(child, s) ? (s === 'AM' ? 'The AM is closed after noon' : 'The PM opens at noon') : null"
                                    class="rounded-2xl border px-3 py-2.5 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:cursor-not-allowed disabled:opacity-50"
                                    :class="session === s
                                        ? 'border-indigo-500 bg-indigo-50/70 shadow-sm dark:border-indigo-400 dark:bg-indigo-500/15'
                                        : 'border-slate-200 bg-white hover:border-slate-300 dark:border-white/10 dark:bg-night-800 dark:hover:border-white/20'">
                                <span class="flex items-center justify-between gap-2">
                                    <span class="text-[0.7333rem] font-bold uppercase tracking-wide"
                                          :class="session === s ? 'text-indigo-700 dark:text-indigo-300' : 'text-slate-500 dark:text-slate-400'"
                                          x-text="sessionName(s)"></span>
                                    <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.6667rem] font-semibold"
                                          :class="slotAt(child, s)?.out
                                              ? 'bg-slate-100 text-slate-600 dark:bg-white/10 dark:text-slate-300'
                                              : (slotAt(child, s) ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-200' : 'bg-amber-50 text-amber-800 dark:bg-amber-500/15 dark:text-amber-200')"
                                          x-text="slotAt(child, s)?.out ? '✓ Done' : (slotAt(child, s) ? (day === today ? '● In' : '! No sign-out') : 'To do')"></span>
                                </span>
                                {{-- First in and last out, and the block's count and
                                     total: the block is a selector, half the dialog
                                     wide, and that is all that fits it legibly. The
                                     entries themselves, with their checks, are listed
                                     in full under the blocks. --}}
                                <template x-if="slotAt(child, s)">
                                    <span class="mt-1.5 block" data-session-summary>
                                        <span class="block text-sm font-semibold tabular-nums"><span x-text="slotAt(child, s).in"></span> <span class="font-normal text-slate-400">→</span> <span x-text="slotAt(child, s).out || 'now'" :class="slotAt(child, s).out ? '' : 'text-emerald-700 dark:text-emerald-300'"></span></span>
                                        <span class="block text-[0.6667rem] text-slate-500 dark:text-slate-400"
                                              x-text="entriesOf(slotAt(child, s)).length + ' check-in' + (entriesOf(slotAt(child, s)).length === 1 ? '' : 's') + ' · ' + spanText(slotTotal(slotAt(child, s)).closed) + (slotTotal(slotAt(child, s)).open ? ' + open' : '')"></span>
                                    </span>
                                </template>
                                <template x-if="! slotAt(child, s)">
                                    <span class="mt-1.5 block text-sm font-semibold tabular-nums text-slate-400 dark:text-slate-500">— : —</span>
                                </template>
                                <template x-if="! slotAt(child, s)">
                                    <span class="block text-[0.7333rem] text-slate-500 dark:text-slate-400">Not clocked in</span>
                                </template>
                            </button>
                        </template>
                    </div>
                </template>

                {{-- One session a day: the one line says it all. --}}
                <template x-if="sessionsOf(child).length === 1">
                    <span class="mt-3 block"><span class="inline-flex items-center gap-2 rounded-full px-3.5 py-1.5 text-xs font-semibold"
                          :class="isIn(child) ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-200' : 'bg-slate-100 text-slate-600 dark:bg-white/10 dark:text-slate-300'" data-status-chip>
                        <span class="h-2 w-2 rounded-full" :class="isIn(child) ? 'bg-emerald-500' : 'border border-slate-400'" aria-hidden="true"></span>
                        <span x-text="isIn(child) ? 'In since ' + (dayOf(child)?.in_at_label || lastEntry(child)?.in) : (missingOut(child) ? 'In ' + (dayOf(child)?.in || lastEntry(child)?.in) + ' · no sign-out recorded' : (isOut(child) ? 'Left at ' + lastEntry(child)?.out : 'Currently out'))"></span>
                    </span></span>
                </template>

                {{-- The alerts on the child's record — allergy, medical, a
                     court order — the moment the child is selected, before
                     anything is clocked. Read from the record; put right there. --}}
                <template x-if="(child.alerts || []).length">
                    <div class="mt-3 flex flex-col gap-1.5" data-child-alerts>
                        <template x-for="a in child.alerts" :key="a.label + a.text">
                            {{-- Same look as every other screen (<x-child-alert>): colour and icon by kind, solid when severe. --}}
                            <div class="na-alert na-alert-block" :class="'na-alert--' + a.type + (a.severe ? ' na-alert--severe' : '')" :data-alert-chip="a.type">
                                <span x-html="a.icon"></span>
                                <span x-text="a.label + ': ' + a.text + (a.severity && ! a.severe ? ' · ' + a.severity : '')"></span>
                                <span x-show="a.severe" class="na-alert-sev">Severe</span>
                            </div>
                        </template>
                    </div>
                </template>

                {{-- Who may take the child home, and who must not, before
                     anybody clocks them out. A restriction beats the tick. --}}
                <div class="mt-3 flex flex-col gap-1.5 text-left text-[13px]" data-child-pickup>
                    <template x-if="(child.barred || []).length">
                        <div class="rounded-xl px-3 py-2 font-semibold" style="background: #ffe4e6; color: #9f1239;" x-text="'Must not collect: ' + child.barred.join(' · ')"></div>
                    </template>
                    <div class="rounded-xl bg-slate-50 px-3 py-2 text-slate-700 dark:bg-white/5 dark:text-slate-200"
                         x-text="(child.cleared || []).length ? 'Cleared to collect: ' + child.cleared.join(', ') : 'Nobody is cleared to collect this child. Please check with the office.'"></div>
                </div>

                {{-- A day gone with an arrival and no clock-out (QA #7, 12 Nov
                     2026). Above the tabs, because a day gone opens on its
                     comments. The director fixes it here: the button throws
                     Edit and opens the day's own correcting form on the Out
                     time — the same form, the same endpoints, as Edit mode.
                     Anybody else is told who can. --}}
                <template x-if="missingOut(child) && ! correcting(child)">
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-amber-50 px-3 py-2.5 text-left text-[13px] text-amber-900 dark:bg-amber-500/15 dark:text-amber-100" role="note" data-missing-sign-out-note>
                        <span><b>Missing sign-out.</b> <span x-text="'Clocked in at ' + (dayOf(child)?.in || lastEntry(child)?.in) + ' and never clocked out.'"></span></span>
                        @if($canAmend)
                            <button type="button" @click="fixSignOut()" class="min-h-10 rounded-full bg-amber-600 px-4 text-sm font-semibold text-white transition hover:bg-amber-700" data-fix-sign-out>Fix sign-out time</button>
                        @else
                            <span class="text-amber-800/80 dark:text-amber-200/80">A director can add the time.</span>
                        @endif
                    </div>
                </template>

                {{-- Today, or the day's earlier comments: a segmented pill
                     under the status. The first segment is named for the day
                     when the day is not today. --}}
                <div class="mx-auto mt-4 inline-flex rounded-full bg-[#F2F4F9] p-1 dark:bg-white/10" role="tablist" aria-label="Today or past comments" data-dialog-tabs>
                    <button type="button" role="tab" :aria-selected="tab === 'today' ? 'true' : 'false'" @click="tab = 'today'"
                            :class="tab === 'today' ? 'bg-white text-[#1C2130] shadow-[0_1px_2px_rgba(20,24,40,.08),0_2px_6px_rgba(20,24,40,.06)] dark:bg-night-800 dark:text-white' : 'text-[#5F6676] hover:text-[#1C2130] dark:text-slate-300 dark:hover:text-white'"
                            class="min-h-10 rounded-full px-4 text-sm font-semibold transition" data-tab-today
                            x-text="day === today ? 'Today' : dayShort(day)"></button>
                    <button type="button" role="tab" :aria-selected="tab === 'past' ? 'true' : 'false'" @click="showPast()"
                            :class="tab === 'past' ? 'bg-white text-[#1C2130] shadow-[0_1px_2px_rgba(20,24,40,.08),0_2px_6px_rgba(20,24,40,.06)] dark:bg-night-800 dark:text-white' : 'text-[#5F6676] hover:text-[#1C2130] dark:text-slate-300 dark:hover:text-white'"
                            class="min-h-10 rounded-full px-4 text-sm font-semibold transition" data-tab-past>Past comments</button>
                </div>

                {{-- The day: what the dialog has always shown. --}}
                <div x-show="tab === 'today'" data-tab-panel-today>

                {{-- Correcting the checks. A day already gone, or Edit on a
                     child who is already in today: the arrival check, and
                     the leaving check once there is one. Codes only — the
                     times on a day gone are the register's to correct. --}}
                <template x-if="correcting(child)">
                    <form class="mt-5 text-left" @submit.prevent="saveDay()">
                        {{-- The times. Written through the register's own sign-in
                             and retime endpoints, so a time set here is a time
                             set on the register — same row, same amendment
                             record of who changed it. A day with no arrival
                             takes one from here for the same reason. --}}
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label for="ci-in" class="block text-sm font-semibold">In</label>
                                <input id="ci-in" type="time" step="60" x-model="inTime" class="mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm tabular-nums dark:border-white/10 dark:bg-night-800">
                            </div>
                            <div>
                                <label for="ci-out" class="block text-sm font-semibold">Out</label>
                                <input id="ci-out" type="time" step="60" x-model="outTime" :disabled="! inTime" class="mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm tabular-nums disabled:opacity-40 dark:border-white/10 dark:bg-night-800">
                            </div>
                        </div>
                        <p x-show="! slotOf(child)" class="mt-2 text-xs text-slate-500 dark:text-slate-400">No arrival is recorded for this day. Give an In time to record one.</p>

                        <template x-if="slotOf(child) || inTime">
                            <div class="mt-4 space-y-4">
                                <div>
                                    <label for="ci-code-in" class="block text-sm font-semibold">Arrival check</label>
                                    <select id="ci-code-in" x-model.number="codeIn" class="mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm dark:border-white/10 dark:bg-night-800">
                                        <template x-for="entry in codes" :key="'in-' + entry.code">
                                            <option :value="entry.code" x-text="entry.code + ' · ' + entry.label"></option>
                                        </template>
                                    </select>
                                    <textarea x-show="needsNote(codeIn)" x-cloak x-model="noteIn" rows="2" maxlength="120" placeholder="What was seen — required for “Other”"
                                              class="mt-2 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-night-800"></textarea>
                                </div>

                                <template x-if="outTime">
                                    <div>
                                        <label for="ci-code-out" class="block text-sm font-semibold">Leaving check</label>
                                        <select id="ci-code-out" x-model.number="codeOut" class="mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm dark:border-white/10 dark:bg-night-800">
                                            <template x-for="entry in codes" :key="'out-' + entry.code">
                                                <option :value="entry.code" x-text="entry.code + ' · ' + entry.label"></option>
                                            </template>
                                        </select>
                                        <textarea x-show="needsNote(codeOut)" x-cloak x-model="noteOut" rows="2" maxlength="120" placeholder="What was seen — required for “Other”"
                                                  class="mt-2 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-night-800"></textarea>
                                    </div>
                                </template>

                                <p x-show="error" x-cloak class="rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-700 dark:bg-rose-500/10 dark:text-rose-300" x-text="error"></p>

                                <button type="submit" :disabled="saving || ! dayChanged()"
                                        class="w-full rounded-xl bg-indigo-600 py-3 text-sm font-bold text-white transition hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-40"
                                        x-text="saving ? 'Saving…' : (slotOf(child) ? 'Save changes' : 'Record arrival')"></button>
                            </div>
                        </template>

                        {{-- Take the arrival off the day. Through the register's
                             remove endpoint, which writes the removal down. --}}
                        <template x-if="slotOf(child)">
                            <button type="button" @click="removeDay()" :disabled="saving"
                                    class="mt-3 w-full rounded-xl border border-rose-200 py-2 text-xs font-semibold text-rose-700 transition hover:bg-rose-50 disabled:opacity-40 dark:border-rose-500/30 dark:text-rose-300 dark:hover:bg-rose-500/10">
                                Not attending — remove this day's arrival
                            </button>
                        </template>
                    </form>
                </template>

                {{-- Every clock-in and clock-out of the day, in order, each
                     with the check taken at it. A child who left at eleven and
                     came back at one has two entries, and both stay: the
                     client's rule is that nothing on the day's clock is
                     overwritten. A School Age day names the block on each row,
                     because the AM and the PM are two rows on the register. --}}
                <template x-if="! correcting(child) && dayEntries(child).length">
                    <div class="mt-5 rounded-xl bg-slate-50 px-3 py-2.5 text-left dark:bg-white/5" data-entries>
                        <p class="text-[0.6667rem] font-bold uppercase tracking-wide text-slate-500 dark:text-slate-400"
                           x-text="'Today\'s entries · ' + dayEntries(child).length"></p>
                        <ol class="mt-1.5 space-y-1 text-xs tabular-nums">
                            <template x-for="(entry, i) in dayEntries(child)" :key="'entry-' + i">
                                <li class="flex items-baseline gap-2">
                                    <span class="w-3 shrink-0 text-slate-400 dark:text-slate-500" x-text="i + 1"></span>
                                    <template x-if="sessionsOf(child).length > 1"><span class="w-6 shrink-0 text-[0.6rem] font-bold uppercase tracking-wide text-slate-500 dark:text-slate-400" x-text="entry.session" data-entry-session></span></template>
                                    <span class="flex-1 whitespace-nowrap">In <b x-text="entry.in"></b><template x-if="entry.in_code !== null && entry.in_code !== undefined"><span class="att-chip att-chip-xs ml-1" :class="entry.in_code === 0 ? 'att-chip-ok' : 'att-chip-sick'" :title="codeLabel(entry.in_code) + (entry.in_note ? ' — ' + entry.in_note : '')" x-text="entry.in_code" data-entry-in-code></span></template> <span class="text-slate-400">→</span> <span x-text="entry.out ? 'Out ' : ''"></span><b x-text="entry.out || (day === today ? 'now' : 'no sign-out')" :class="entry.out ? '' : (day === today ? 'text-emerald-700 dark:text-emerald-300' : 'text-amber-700 dark:text-amber-300')"></b><template x-if="entry.out && entry.out_code !== null && entry.out_code !== undefined"><span class="att-chip att-chip-xs ml-1" :class="entry.out_code === 0 ? 'att-chip-ok' : 'att-chip-sick'" :title="codeLabel(entry.out_code) + (entry.out_note ? ' — ' + entry.out_note : '')" x-text="entry.out_code" data-entry-out-code></span></template></span>
                                    <span class="shrink-0 text-[0.6667rem]" :class="entry.out ? 'text-slate-500 dark:text-slate-400' : (day === today ? 'font-semibold text-emerald-700 dark:text-emerald-300' : 'font-semibold text-amber-700 dark:text-amber-300')" x-text="entry.out ? spanText(spanOf(entry)) : (day === today ? 'open' : 'missing')"></span>
                                </li>
                            </template>
                        </ol>
                        <p class="mt-1.5 flex items-center justify-between border-t border-slate-200/70 pt-1.5 text-[0.6667rem] dark:border-white/10">
                            <span class="text-slate-500 dark:text-slate-400">Total</span>
                            <span class="font-semibold" x-text="spanText(dayTotal(child)) + (isIn(child) ? ' so far' : '')"></span>
                        </p>
                    </div>
                </template>

                {{-- The notes on the day, for the row on screen. Keyed on the
                     row, so switching AM to PM, or clocking in, makes it afresh. --}}
                <template x-if="! correcting(child) && slotOf(child)">
                    <div>
                        <template x-for="slot in [slotOf(child)]" :key="'comments-' + slot.id">
                            <div class="mt-3"><x-attendance-comments /></div>
                        </template>
                    </div>
                </template>

                {{-- Before the first clock-in there is no row yet for a note
                     to sit on, so the same box holds the words and they go in
                     with the clock-in (the store route files them on the new
                     row). Drawn as the box above: COMMENT, then "+ Add a
                     comment", then the words once typed — press to change. --}}
                <template x-if="! correcting(child) && ! slotOf(child)">
                    <div class="mt-5 text-left" data-first-comment>
                        <div class="mb-2 flex items-baseline justify-between gap-3">
                            <p class="text-[0.6667rem] font-bold uppercase tracking-wide text-slate-500 dark:text-slate-400">Comment</p>
                            <template x-if="child?.last_comment_on">
                                <p class="text-[13px] leading-[18px] text-[#5F6676] dark:text-slate-400" data-last-comment>
                                    Last comment: <span x-text="dayShort(child.last_comment_on)"></span> ·
                                    <button type="button" @click="showPast(child.last_comment_on)" class="font-semibold text-[#4C5A9E] underline-offset-2 hover:underline dark:text-indigo-300" data-view-last-comment>View</button>
                                </p>
                            </template>
                        </div>
                        <button type="button" x-show="! firstCommentOpen && firstComment.trim() === ''" @click="openFirstComment()" data-add-first-comment
                                class="flex min-h-14 w-full items-center gap-3 rounded-2xl bg-slate-50 px-5 text-left text-base text-slate-500 transition hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 dark:bg-white/5 dark:text-slate-400 dark:hover:bg-white/10">
                            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                            Add a comment
                        </button>
                        <div x-show="firstCommentOpen" x-cloak class="flex flex-col gap-3 rounded-2xl border border-indigo-300 bg-white p-4 dark:border-indigo-400/60 dark:bg-night-800">
                            <label for="ci-first-comment" class="sr-only">Comment</label>
                            <textarea id="ci-first-comment" x-ref="firstComment" x-model="firstCommentDraft" rows="2" maxlength="1000"
                                      placeholder="Write a comment…"
                                      @keydown.meta.enter.prevent="saveFirstComment()" @keydown.ctrl.enter.prevent="saveFirstComment()" @keydown.escape.prevent="cancelFirstComment()"
                                      class="w-full resize-none rounded-lg border-0 bg-transparent p-0 text-lg text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-0 dark:text-slate-100"></textarea>
                            <div class="flex items-center justify-between gap-3">
                                <span class="text-sm text-slate-400 dark:text-slate-500">Ctrl+Enter to save · Esc to cancel</span>
                                <span class="flex gap-2">
                                    <button type="button" @click="cancelFirstComment()"
                                            class="min-h-10 rounded-full bg-slate-100 px-5 text-base font-semibold text-slate-600 transition hover:bg-slate-200 dark:bg-white/10 dark:text-slate-200 dark:hover:bg-white/20">Cancel</button>
                                    <button type="button" @click="saveFirstComment()" :disabled="firstCommentDraft.trim() === ''"
                                            :class="firstCommentDraft.trim() !== '' ? 'bg-slate-800 text-white hover:bg-slate-900 dark:bg-slate-100 dark:text-slate-900 dark:hover:bg-white' : 'cursor-not-allowed bg-slate-200 text-slate-500 dark:bg-white/10 dark:text-slate-400'"
                                            class="min-h-10 rounded-full px-6 text-base font-semibold transition">Save</button>
                                </span>
                            </div>
                        </div>
                        <div x-show="! firstCommentOpen && firstComment.trim() !== ''" x-cloak role="button" tabindex="0" @click="openFirstComment()" @keydown.enter.prevent="openFirstComment()" data-first-comment-preview
                             class="flex min-h-14 w-full cursor-pointer flex-wrap items-center justify-between gap-x-4 gap-y-1 rounded-2xl bg-slate-50 px-5 py-3 text-left transition hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 dark:bg-white/5 dark:hover:bg-white/10">
                            <p class="min-w-0 flex-1 whitespace-pre-line text-base text-slate-800 dark:text-slate-100" x-text="firstComment"></p>
                            <span class="shrink-0 text-sm text-slate-500 dark:text-slate-400">Goes in with the clock-in</span>
                        </div>
                    </div>
                </template>

                </div>

                {{-- The child's earlier comments, by day. Fetched when the
                     tab opens; the partial is the same one the comments log
                     opens a child on. --}}
                <div x-show="tab === 'past'" x-cloak data-tab-panel-past>
                    @include('attendance.partials.past-comments')
                </div>

                {{-- The clock: on today only. A day gone is read, not lived,
                     unless the director has Edit on — and then it is the
                     correcting form above, not this. --}}
                <template x-if="! correcting(child) && ! readOnly()">
                    <form class="mt-5 text-left" @submit.prevent="clockChild()">
                        {{-- The arrival check is read off the entries card above
                             (17 Oct 2026); a second panel saying the same code was
                             a repeat. A change of condition is corrected in Edit. --}}
                        <label for="ci-code" class="block text-sm font-semibold" x-text="slotIn(child) ? 'Leaving check' : 'Health code'"></label>
                        {{-- Clocking out, the box opens on the arrival check — the
                             code the child came in with, shown in the panel above
                             with who took it — and can be changed: a child who
                             came in well and is going home with a temperature
                             leaves with the code the teacher sees now, not the
                             morning's. The centre asked for this on 16 Oct 2026;
                             before, the box was read-only and a change went
                             through Edit. --}}
                        <select id="ci-code" x-model.number="code" data-code-select
                                class="mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm dark:border-white/10 dark:bg-night-800">
                            <template x-for="entry in codes" :key="entry.code">
                                {{-- :selected as well as x-model: the options are
                                     drawn after the value is set, and without it
                                     the select falls back to its first option. --}}
                                <option :value="entry.code" :selected="Number(entry.code) === Number(code)" x-text="entry.code + ' · ' + entry.label"></option>
                            </template>
                        </select>

                        <div x-show="needsNote(code)" x-cloak class="mt-3">
                            <label for="ci-note" class="block text-sm font-semibold">Note</label>
                            <textarea id="ci-note" x-model="note" rows="2" maxlength="120" placeholder="What was seen — required for “Other”"
                                      class="mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-night-800"></textarea>
                        </div>

                        <p class="mt-2 text-xs text-slate-500 dark:text-slate-400" x-text="slotIn(child) ? 'Opens on the arrival check. Change it if the child is leaving in a different condition.' : 'Defaults to 0 · Normal. Choose another code when something was seen.'"></p>

                        {{-- The day's comment is the card above the form (17 Oct
                             2026), written and changed there; the clock form
                             no longer carries a box of its own. --}}

                        <p x-show="error" x-cloak class="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-700 dark:bg-rose-500/10 dark:text-rose-300" x-text="error"></p>

                        <button type="submit" :disabled="saving"
                                :class="slotIn(child) ? 'bg-rose-600 hover:bg-rose-700' : 'bg-emerald-600 hover:bg-emerald-700'"
                                class="mt-5 min-h-[3.25rem] w-full rounded-full text-sm font-bold text-white transition disabled:cursor-not-allowed disabled:opacity-50"
                                x-text="saving ? 'Saving…' : (slotIn(child) ? 'Clock out' : (slotOut(child) ? 'Clock in again' : 'Clock in')) + (sessionsOf(child).length > 1 ? ' · ' + sessionName(session) : '')"></button>
                    </form>
                </template>

                <template x-if="! correcting(child) && ! readOnly() && slotOut(child)">
                    <p class="mt-3 text-xs text-slate-500 dark:text-slate-400">
                        Clocking in again keeps the <b x-text="slotOf(child).out"></b> clock-out on the record.
                        @if($canAmend) Switch <b>Edit mode</b> on to correct the checks. @endif
                    </p>
                </template>
            </div>
        </div>
    </template>

    <p x-show="toast" x-cloak class="fixed bottom-6 left-1/2 z-50 -translate-x-1/2 rounded-xl bg-slate-900 px-5 py-3 text-sm font-semibold text-white shadow-xl dark:bg-white dark:text-slate-900" role="status" aria-live="polite" x-text="toast"></p>

    {{-- The picker. One on the page, moved to whichever cell was pressed. --}}
    <template x-if="picker">
        <div>
            <div class="fixed inset-0 z-40" @click="closePicker()" aria-hidden="true"></div>

            <div class="absolute z-50 w-[19rem] rounded-xl border border-slate-200 bg-white p-3 shadow-xl dark:border-white/10 dark:bg-slate-900"
                 :style="'top:' + picker.top + 'px; left:' + picker.left + 'px'"
                 role="dialog" :aria-label="'Health check for ' + picker.name"
                 @keydown.escape.window="closePicker()">
                <p class="text-xs font-semibold" x-text="picker.title + picker.when"></p>
                <p class="mt-0.5 text-[0.7333rem] text-slate-500 dark:text-slate-400">Choose what was seen. Nothing is recorded until you do.</p>

                <div class="mt-2 grid grid-cols-2 gap-1">
                    <template x-for="entry in codes" :key="entry.code">
                        <button type="button" @click="save(entry.code)" :disabled="saving"
                                :class="entry.code === picker.current
                                    ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-900'
                                    : 'hover:bg-slate-100 dark:hover:bg-white/10'"
                                class="flex items-center gap-1.5 rounded-lg px-2 py-2 text-left text-[0.7333rem] font-medium transition disabled:opacity-50">
                            <span class="w-4 shrink-0 text-center tabular-nums" x-text="entry.code"></span>
                            <span class="truncate" x-text="entry.label"></span>
                        </button>
                    </template>
                </div>

                <label class="mt-2 block">
                    <span class="sr-only">Note</span>
                    <input x-model="note" maxlength="120" placeholder="Note — required for “Other”"
                           class="w-full rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs dark:border-white/10 dark:bg-slate-900">
                </label>

                <p x-show="error" x-cloak class="mt-2 rounded-lg bg-rose-50 px-2 py-1.5 text-[0.7333rem] text-rose-700 dark:bg-rose-500/10 dark:text-rose-300" x-text="error"></p>

                <div class="mt-2 flex justify-end border-t border-slate-100 pt-2 dark:border-white/10">
                    <button type="button" @click="closePicker()" class="text-[0.7333rem] font-semibold text-slate-500 transition hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-100">Cancel</button>
                </div>
            </div>
        </div>
    </template>
</div>

{{-- The earlier comments' state and fetching, shared with the comments log. --}}
@include('attendance.partials.past-comments-js')

<script>
// The day picker: the register's week picker, for one day. Same month grid,
// same lit cell and underline for today, same footer — but a day is chosen,
// not a Monday, and nothing after today can be.
function dayPicker() { return {
    open: false,
    x: 0,
    y: 0,
    hover: null,
    current: @js($date),
    today: @js($today),
    cursor: @js($date),

    iso(date) {
        return date.getFullYear() + '-'
            + String(date.getMonth() + 1).padStart(2, '0') + '-'
            + String(date.getDate()).padStart(2, '0');
    },

    get monthLabel() {
        return new Date(this.cursor + 'T00:00:00')
            .toLocaleDateString(undefined, {month: 'long', year: 'numeric'});
    },

    get cells() {
        const base = new Date(this.cursor + 'T00:00:00');
        const first = new Date(base.getFullYear(), base.getMonth(), 1);
        const start = new Date(base.getFullYear(), base.getMonth(), 1 - first.getDay());
        const out = [];

        for (let i = 0; i < 42; i++) {
            const day = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);

            // A last row lying entirely in the next month is a row of nothing.
            if (i >= 35 && day.getMonth() !== base.getMonth()) { break; }

            const key = this.iso(day);
            out.push({
                key,
                day: day.getDate(),
                outside: day.getMonth() !== base.getMonth(),
                today: key === this.today,
                future: key > this.today,
            });
        }

        return out;
    },

    /** Lit as a circle: the day being pointed at, or the one being looked at. */
    lit(cell) {
        return cell.key === (this.hover || this.current);
    },

    label(day) {
        return new Date(day + 'T00:00:00')
            .toLocaleDateString(undefined, {weekday: 'short', month: 'short', day: 'numeric'});
    },

    step(months) {
        const base = new Date(this.cursor + 'T00:00:00');
        this.cursor = this.iso(new Date(base.getFullYear(), base.getMonth() + months, 1));
    },

    place() {
        const box = this.$refs.trigger.getBoundingClientRect();
        // Held off both edges, so it never opens half off-screen.
        this.x = Math.max(12, Math.min(box.left + box.width / 2 - 152, window.innerWidth - 316));
        this.y = box.bottom + 8;
    },

    toggle() {
        if (this.open) { this.open = false; return; }
        // Opens on the day being looked at, not on whatever month was left
        // showing the last time it was used.
        this.cursor = this.current;
        this.hover = null;
        this.place();
        this.open = true;
    },

    // `href` is the roster's dayHref(day), which carries the room chosen on
    // the chips (QA #16, 12 Nov 2026); the bare address is the fallback.
    go(day, href = null) {
        if (! day || day > this.today) return;
        window.location.assign(href || (day === this.today ? @js(route('check-in.index')) : @js(route('check-in.index')) + '?date=' + day));
    },
}; }
</script>
<script>
function checkInGrid() { return {
    rows: @js($rows->keyBy('id')),

    /*
     * The sync (11 Dec 2026). Every count here is worked out from `rows`, and
     * `rows` used to be only what the page was drawn with: a browser left
     * open read 9 in Toddler while the iPad that had checked in two more
     * read 11. So the page asks the server for the same rows again every
     * few seconds, and the moment it is looked at again (tab, tablet woken,
     * back online), and swaps them in. A child whose dialog is open, or a
     * save under way, waits for the next round: a sync never writes over
     * what somebody is in the middle of.
     */
    awaited: @js($stats['awaited']),
    syncedAt: null,
    syncFailed: false,
    syncing: false,
    syncEvery: 15000,

    init() {
        this.syncedAt = new Date();
        // When any device saves anything, the layout's live sync calls this
        // instead of redrawing the page (resources/js/live-sync.js).
        window.liveSyncRefresh = async () => {
            await this.sync();
            if (this.syncFailed) throw new Error('sync failed');
        };
        setInterval(() => this.sync(), this.syncEvery);
        document.addEventListener('visibilitychange', () => { if (! document.hidden) this.sync(); });
        window.addEventListener('focus', () => this.sync());
        window.addEventListener('online', () => this.sync());
    },

    async sync() {
        if (this.syncing || this.saving || document.hidden) return;
        this.syncing = true;
        try {
            const url = new URL(window.location.href);
            url.searchParams.set('sync', '1');
            const response = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (! response.ok) throw new Error('sync ' + response.status);
            const data = await response.json();
            this.applySync(data);
            this.syncedAt = new Date();
            this.syncFailed = false;
        } catch (e) {
            this.syncFailed = true;
        } finally {
            this.syncing = false;
        }
    },

    applySync(data) {
        if (this.saving) return; // a save began while we were asking; next round
        const fresh = data.rows ?? {};
        // `child` stays set after the dialog closes; only an open one is busy.
        const busyId = this.dialogOpen && this.child ? String(this.child.id) : null;
        const pickedId = this.picker ? String(this.picker.childId ?? '') : null;

        // Gone from the roll (withdrawn, moved out of view): gone here too.
        Object.keys(this.rows).forEach(id => {
            if (! (id in fresh) && id !== busyId) delete this.rows[id];
        });

        // Updated in place, so a card or dialog holding a row keeps holding it.
        Object.entries(fresh).forEach(([id, row]) => {
            if (id === busyId || id === pickedId) return;
            if (this.rows[id]) Object.assign(this.rows[id], row);
            else this.rows[id] = row;
        });

        if (typeof data.awaited === 'number') this.awaited = data.awaited;
        this.dayComments = this.collectDayComments();
    },

    syncLabel() {
        return this.syncedAt
            // The centre's clock, like every other time on the page.
            ? this.syncedAt.toLocaleTimeString('en-US', { timeZone: this.timezone, hour: 'numeric', minute: '2-digit', second: '2-digit' })
            : '—';
    },
    // The rooms in the order the centre says them, youngest first, so the
    // chips drawn here read the same as the ones drawn by the server.
    roomOrder: @js(\App\Services\ClassroomAssignment::rooms()),
    codes: @js($codes),
    today: @js($today),
    // The sheet's columns, and which of them are a weekend: the sheet draws
    // its day cells from these rather than the server writing a cell a child
    // a day (QA, page weight, 12 Nov 2026).
    sheetDays: [{!! $days->map(fn ($day) => "'".$day->toDateString()."'")->implode(', ') !!}],
    sheetWeekend: [{!! $days->filter(fn ($day) => $day->isWeekend())->map(fn ($day) => "'".$day->toDateString()."'")->implode(', ') !!}],
    // The centre's clock, not the device's: the noon rule and the open
    // entries' "so far" read the same timezone the times on screen are in.
    timezone: @js(config('app.timezone')),
    canAmend: @js($canAmend),
    // Off until it is thrown, today or any day: a day already gone opens
    // read-only (20 Oct 2026), for reading its comments, and the director
    // switches Edit on to correct it.
    editing: false,
    icons: {
        lock: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>',
        edit: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>',
    },
    search: '',
    // The room the screen opens on: a teacher's own, the director's everyone,
    // or the one the address names (/check-in?infant). The address follows
    // the chips from then on — see pickRoom() — so the link can be copied.
    room: @js($defaultRoom),

    // The room the page opened on, so the day stepper knows when "All" has
    // to be said out loud — see dayHref().
    openedRoom: @js($defaultRoom),

    /**
     * A chip pressed: the room, and the address to match — /check-in?infant.
     * The day stays in the address, so a reload of a day gone stays on it.
     */
    pickRoom(room) {
        this.room = room;
        try {
            const slug = room.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
            const rest = this.addressRest(this.day);
            const query = [slug, ...rest].filter(Boolean).join('&');
            const url = window.location.pathname + (query ? '?' + query : '');
            if (url !== window.location.pathname + window.location.search) history.replaceState(null, '', url);
        } catch { /* nothing to update outside a browser */ }
    },

    /** The address's parts other than the room, for a day: date, view, span. */
    addressRest(date) {
        const parts = [];
        if (date && date !== this.today) parts.push('date=' + date);
        if (this.view === 'sheet') parts.push('view=sheet');
        try {
            const span = new URLSearchParams(window.location.search).get('span');
            if (span) parts.push('span=' + encodeURIComponent(span));
        } catch { /* no address outside a browser */ }
        return parts;
    },

    /**
     * Another day's address, keeping the room the chips are on.
     *
     * The stepper, the calendar and "Today" used to go to ?date= alone, and
     * the next day opened on the default room — every room for the
     * director, their own for a teacher — whatever had been picked (QA #16,
     * 12 Nov 2026). "All" is sent as room=all when the page would otherwise
     * open on one room.
     */
    dayHref(date) {
        const room = this.room ? 'room=' + encodeURIComponent(this.room) : (this.openedRoom !== '' ? 'room=all' : '');
        const query = [...this.addressRest(date), room].filter(Boolean).join('&');
        return @js(route('check-in.index')) + (query ? '?' + query : '');
    },
    picker: null,
    note: '',
    error: '',
    saving: false,

    /* ---- the roster: today, one card a child ----

       Worked from the same rows as the sheet. Every count here is derived
       from those rows on each read rather than carried as a running total,
       so a card and the number above it can never disagree. */
    view: @js($view),
    day: @js($date),  // the day the roster is about: today, or the one a director chose
    child: null,      // the card last opened in the dialog
    dialogOpen: false,
    // The note typed before the first clock-in, when there is no row yet
    // to put it on; sent with the clock-in — see data-first-comment.
    firstCommentOpen: false,
    firstComment: '',
    // What is being typed; Save makes it the note, Cancel drops it.
    firstCommentDraft: '',
    // Only the cards with a comment on the day — the chip beside the rooms.
    withComments: false,
    // The day's comments across every child, newest first, for the panel.
    dayComments: @js($dayComments),
    logUrl: @js(route('comments.index')),
    // The dialog's tab: the day, or the child's earlier comments.
    tab: 'today',
    // The earlier comments, as pastCommentsMixin() keeps them.
    ...pastCommentsMixin({ childrenUrl: @js(url('/children')), today: @js($today) }),
    code: 0,
    codeIn: 0,        // the checks being corrected, and what they were
    noteIn: '',
    codeOut: 0,
    noteOut: '',
    inTime: '',       // the times, as the fields hold them: "08:05"
    outTime: '',
    was: null,
    session: 'FULL',  // the session the dialog is on: AM, PM, or the whole day
    // The door's own endpoints: nothing the door writes reaches the register.
    urls: {
        signIn: @js(route('check-in.day')),
        retime: @js(route('check-in.day.retime')),
        remove: @js(route('check-in.day.remove')),
    },

    /** "8:05a" as a time field wants it: "08:05". */
    timeValue(short) {
        const match = /^(\d{1,2}):(\d{2})([ap])$/.exec(short || '');
        if (! match) return '';
        let hours = Number(match[1]) % 12;
        if (match[3] === 'p') hours += 12;
        return String(hours).padStart(2, '0') + ':' + match[2];
    },
    toast: '',
    toastTimer: null,

    /** Another day: a new page, so the rows are the server's. */
    goTo(date) {
        if (! date) return;
        window.location.assign(this.dayHref(date));
    },

    /**
     * Whether the dialog is correcting checks rather than clocking.
     *
     * Always on a day already gone — nothing is clocked there. Today, only
     * in Edit and only on a child who has already arrived: their arrival
     * check can be put right (and the leaving one, once there is one). A
     * child not yet in is clocked in, Edit or not, because that is what a
     * card at the door is for.
     */
    correcting(row) {
        // A day gone is corrected only with Edit on; otherwise it is read.
        if (this.day !== this.today) return this.canAmend && this.editing;
        return this.editing && !! this.slotOf(row);
    },

    /** A day already gone with Edit off: nothing on it takes a press. */
    readOnly() {
        return this.day !== this.today && ! (this.canAmend && this.editing);
    },

    /** Whether anything in the form differs from what the day holds. */
    dayChanged() {
        if (! this.was) return this.inTime !== '';

        return this.inTime !== this.timeValue(this.was.in)
            || (this.outTime || '') !== this.timeValue(this.was.out)
            || this.codeIn !== this.was.in_code || (this.noteIn || '') !== (this.was.in_note || '')
            || (this.outTime && (this.codeOut !== this.was.out_code || (this.noteOut || '') !== (this.was.out_note || '')));
    },

    /**
     * Save the day as the form has it.
     *
     * In order: the arrival, if the day had none (the register's sign-in,
     * which takes the arrival check with it); the times, if they moved (the
     * register's retime); the checks, if they changed (the health endpoint,
     * which knows a past day is the director's). Every one of those writes
     * its own audit entry, so a day edited here reads on the register exactly
     * as if it had been edited there — because it was.
     */
    async saveDay() {
        if (! this.child || this.saving || ! this.dayChanged()) return;

        const row = this.child;
        let day = this.slotOf(row);

        if (! this.inTime) {
            this.error = 'An In time is needed.';
            return;
        }

        for (const [code, note] of [[this.codeIn, this.noteIn], ...(this.outTime ? [[this.codeOut, this.noteOut]] : [])]) {
            if (this.needsNote(code) && ! (note || '').trim()) {
                this.error = 'That code needs a short note saying what was seen.';
                return;
            }
        }

        this.saving = true;
        this.error = '';

        const post = async (url, body) => {
            const response = await window.postJson(url, body);
            const data = await response.json().catch(() => ({}));
            if (! response.ok) {
                throw new Error(Object.values(data.errors ?? {}).flat()[0] || data.message || 'That could not be saved.');
            }
            return data;
        };

        try {
            const base = { child_id: row.id, attendance_date: this.day, session: this.session };

            // 1. No arrival yet: record one, with its check, in one request.
            if (! day) {
                const made = await post(this.urls.signIn, {
                    ...base, signed_in_time: this.inTime,
                    health_code: this.codeIn, health_note: (this.noteIn || '').trim() || null,
                });
                day = { id: made.attendance_id, session: this.session, in: made.time, in_code: made.health_in_code, in_note: made.health_in_note, out: null, out_code: null, out_note: null };
            }

            // 2. The times, where they moved.
            const times = {};
            if (this.inTime !== this.timeValue(day.in)) times.signed_in_time = this.inTime;
            if ((this.outTime || '') !== this.timeValue(day.out) && this.outTime) times.signed_out_time = this.outTime;

            if (Object.keys(times).length) {
                const moved = await post(this.urls.retime, { ...base, ...times });
                day = { ...day, in: moved.time, out: moved.out_time };
            }

            // 3. The checks, where they changed.
            const checks = [];
            if (this.codeIn !== day.in_code || (this.noteIn || '') !== (day.in_note || '')) checks.push(['in', this.codeIn, this.noteIn]);
            if (day.out && (this.codeOut !== day.out_code || (this.noteOut || '') !== (day.out_note || ''))) checks.push(['out', this.codeOut, this.noteOut]);

            for (const [direction, code, note] of checks) {
                const data = await post('/check-in/' + day.id + '/health', { direction, code, note: (note || '').trim() || null });
                if (direction === 'out') { day = { ...day, out_code: data.code, out_note: data.note }; }
                else { day = { ...day, in_code: data.code, in_note: data.note }; }
            }

            this.setSlot(row.id, this.day, this.session, day);

            this.closeChild();
            this.toast = row.display + ': day saved';
            clearTimeout(this.toastTimer);
            this.toastTimer = setTimeout(() => { this.toast = ''; }, 4500);
        } catch (error) {
            this.error = error.message || 'That could not be saved. Check the connection and try again.';
        } finally {
            this.saving = false;
        }
    },

    /** Take the arrival off the day, through the register's remove endpoint. */
    async removeDay() {
        if (! this.child || this.saving || ! this.slotOf(this.child)) return;

        const row = this.child;
        this.saving = true;
        this.error = '';

        try {
            const response = await window.postJson(this.urls.remove, { child_id: row.id, attendance_date: this.day, session: this.session });
            const data = await response.json().catch(() => ({}));
            if (! response.ok) throw new Error(data.message || 'That could not be removed.');

            this.setSlot(row.id, this.day, this.session, null);

            this.closeChild();
            this.toast = row.display + ': arrival removed';
            clearTimeout(this.toastTimer);
            this.toastTimer = setTimeout(() => { this.toast = ''; }, 4500);
        } catch (error) {
            this.error = error.message;
        } finally {
            this.saving = false;
        }
    },
    /** The rooms, in order, with their animal — from the rows themselves. */
    get rooms() {
        const seen = {};
        Object.values(this.rows).forEach(row => { seen[row.room] = row.animal; });
        const rank = room => { const i = this.roomOrder.indexOf(room); return i === -1 ? this.roomOrder.length : i; };
        return Object.keys(seen)
            .sort((a, b) => rank(a) - rank(b) || a.localeCompare(b))
            .map(room => ({room, animal: seen[room] || ''}));
    },

    /**
     * The cards on screen: the room chosen, the search box, and the order —
     * the client's: whoever is in the building first, then whoever has gone
     * home, then whoever has not arrived, A–Z inside each group. It sorts
     * itself: a child clocked in moves to the top as the toast fades. There
     * was a Sort button for a day; the centre asked for the order without it.
     */
    get cards() {
        // On a day gone, a missing sign-out first — it is the one card on
        // that day with something to put right (QA #7, 12 Nov 2026). The
        // sort is stable, so the order below holds inside each group.
        const cards = this.sortedCards();
        return this.day === this.today ? cards : cards.sort((a, b) => this.missingOut(b) - this.missingOut(a));
    },

    sortedCards() {
        const term = this.search.trim().toLowerCase();
        return Object.values(this.rows)
            .filter(row => this.room === '' || row.room === this.room)
            .filter(row => ! this.withComments || this.commentCount(row) > 0)
            .filter(row => term === '' || (row.display + ' ' + row.lan).toLowerCase().includes(term))
            .sort((a, b) => this.dayRank(a) - this.dayRank(b) || a.sort.localeCompare(b.sort));
    },

    /** Where a child's day puts them: in 0, gone home 1, not yet here 2. */
    dayRank(row) { return this.isIn(row) ? 0 : (this.isOut(row) ? 1 : 2); },

    /** The row's record on the day being looked at: first in, last out. */
    dayOf(row) { return row?.byDay?.[this.day] ?? null; },

    /* ---- the sessions: what the dialog clocks and edits ----

       A School Age child books a morning and an afternoon, and each is its
       own row on the register — its own arrival, departure and checks. The
       roster card reads the day as one; the dialog works a session at a
       time, on the one chosen at the top of it. Every other room books the
       whole day as one session, and the dialog is the same dialog. */
    sessionsOf(row) { return row?.sessions?.length ? row.sessions : ['FULL']; },
    // "AM" and "PM", not "morning" and "afternoon" — the client's words.
    sessionName(s) { return {AM: 'AM', PM: 'PM'}[s] || 'Day'; },
    slotAt(row, s) { return row?.bySession?.[this.day]?.[s] ?? null; },
    slotOf(row) { return this.slotAt(row, this.session); },
    slotIn(row) { const slot = this.slotOf(row); return !! (slot && slot.in && ! slot.out); },
    slotOut(row) { const slot = this.slotOf(row); return !! (slot && slot.out); },

    /**
     * Every clock-in and clock-out on a slot, oldest first: [{in, out}, ...].
     *
     * The slot holds first in and last out; its trips hold each [left, back]
     * between. Read together they are the whole day, and the last entry has
     * no out while the child is still here.
     */
    entriesOf(slot) {
        if (! slot || ! slot.in) return [];

        const entries = [];
        let arrived = slot.in;

        for (const [left, back] of slot.trips ?? []) {
            entries.push({ session: slot.session, in: arrived, out: left });
            arrived = back;
        }

        entries.push({ session: slot.session, in: arrived, out: slot.out || null });

        // The checks ride with the latest entry: a child clocked in again
        // is checked again at the door, and that check replaces the row's
        // arrival code (the earlier one stays in the audit), so it belongs
        // beside the latest in. The leaving check sits beside the out it was
        // taken at, and comes off once the child is back in.
        const final = entries[entries.length - 1];
        final.in_code = slot.in_code ?? null;
        final.in_note = slot.in_note ?? null;
        if (final.out) { final.out_code = slot.out_code ?? null; final.out_note = slot.out_note ?? null; }

        return entries;
    },

    /** "0 · Normal" for a saved code, or nothing when no check was taken. */
    codeLabel(code) {
        if (code === null || code === undefined) return '';
        const entry = this.codes.find(c => Number(c.code) === Number(code));

        return entry ? entry.code + ' · ' + entry.label : String(code);
    },

    /** The latest arrival on a slot or a day: the last return, else the first in. */
    latestIn(slot) {
        const trips = slot?.trips ?? [];

        return trips.length ? trips[trips.length - 1][1] : slot?.in;
    },

    /**
     * Every clock-in and clock-out on the child's day, in order.
     *
     * A School Age child has two rows on the register; the door does not say
     * "morning" and "afternoon", it lists the entries. So the rows' entries
     * are read one after the other, the way the day went.
     */
    dayEntries(row) {
        return this.sessionsOf(row).flatMap(s => this.entriesOf(this.slotAt(row, s)));
    },

    lastEntry(row) {
        const entries = this.dayEntries(row);

        return entries.length ? entries[entries.length - 1] : null;
    },

    /* ---- how long: read off the screen's own clock ("7:02a") ----

       The sheet's times are the only ones the page holds, and they are
       enough: minutes since midnight either end, the difference between.
       An open entry runs to now, on the device's clock, which at a door in
       the building is the room's clock too. */
    minutesOf(time) {
        const m = /^(\d{1,2}):(\d{2})([ap])$/.exec(time || '');
        if (! m) return null;
        const hour = (Number(m[1]) % 12) + (m[3] === 'p' ? 12 : 0);

        return hour * 60 + Number(m[2]);
    },

    /** Minutes an entry ran: to its out, or to now while it is open. */
    spanOf(entry) {
        const from = this.minutesOf(entry?.in);
        if (from === null) return 0;
        // Open on a day gone is a missing sign-out, not a stay running to
        // now: it counts nothing until somebody puts the time in (QA #7).
        const to = entry?.out ? this.minutesOf(entry.out) : (this.day === this.today ? this.minutesNow() : null);

        return Math.max(0, (to ?? from) - from);
    },

    /** "2h 13m", "40m", "0m". */
    spanText(minutes) {
        const h = Math.floor(minutes / 60), m = minutes % 60;

        return h ? h + 'h ' + m + 'm' : m + 'm';
    },

    /** A block's closed minutes, and whether an entry is still open. */
    slotTotal(slot) {
        const entries = this.entriesOf(slot);

        return {
            closed: entries.filter(e => e.out).reduce((sum, e) => sum + this.spanOf(e), 0),
            open: entries.some(e => ! e.out),
        };
    },

    /** The day's minutes across every block, open entries counted to now. */
    dayTotal(row) {
        return this.dayEntries(row).reduce((sum, e) => sum + this.spanOf(e), 0);
    },

    /**
     * What the button does next, and on which block.
     *
     * Out of whichever block is open, whatever the time. Otherwise the
     * block is the clock's: before noon the AM, from noon the PM — so a
     * child brought back at ten goes into the AM again, as a second entry
     * there, and one brought back at three into the PM. The block already
     * having an entry makes the press a "back in", else a first "in". The
     * cards above let somebody choose the other block when the clock is
     * wrong about it.
     */
    nextStep(row) {
        const sessions = this.sessionsOf(row);
        const open = sessions.find(s => { const k = this.slotAt(row, s); return !! (k && k.in && ! k.out); });
        if (open) return { session: open, action: 'out' };

        const byClock = this.hourNow() < 12 ? 'AM' : 'PM';
        const session = sessions.length > 1 && sessions.includes(byClock) ? byClock : sessions[sessions.length - 1];

        return { session, action: this.slotAt(row, session) ? 'back' : 'in' };
    },

    /**
     * Minutes since midnight now, on the centre's clock.
     *
     * Read in the app's timezone so a device set to another one — a
     * director travelling, a developer abroad — still puts a noon press in
     * the PM. A test pins it through window.__clockMinutes.
     */
    minutesNow() {
        if (typeof window.__clockMinutes === 'number') return window.__clockMinutes;

        try {
            const parts = new Intl.DateTimeFormat('en-US', { timeZone: this.timezone, hour: 'numeric', minute: 'numeric', hourCycle: 'h23' })
                .formatToParts(new Date());
            const get = type => Number(parts.find(p => p.type === type)?.value);

            return (get('hour') % 24) * 60 + get('minute');
        } catch {
            const now = new Date();

            return now.getHours() * 60 + now.getMinutes();
        }
    },

    hourNow() { return Math.floor(this.minutesNow() / 60); },

    /** Switch the dialog to a session; the form reopens on what it holds. */
    pickSession(s) {
        if (this.blockDisabled(this.child, s)) return;
        this.session = s;
        this.presetCode();
        this.loadForm();
    },

    /**
     * What the health code select opens on.
     *
     * Clocking out, it is the code the child came in with — a child checked
     * in with a 3 is still a 3 at pick-up unless somebody says otherwise —
     * so the leaving check is confirmed rather than retyped, and a code
     * cannot quietly fall back to Normal because nobody touched the box.
     * Clocking in, there is nothing to carry, and it opens on 0.
     */
    presetCode() {
        const slot = this.slotOf(this.child);
        const leaving = this.slotIn(this.child);
        this.code = leaving ? (slot?.in_code ?? 0) : 0;
        this.note = leaving ? (slot?.in_note ?? '') : '';
    },

    /**
     * Whether a block is switched off for now.
     *
     * The half of the day the clock is not in: from noon the AM, before it
     * the PM. A block still open is never off — the child has to be clocked
     * out of it whatever the hour — and Edit mode leaves both on, since a
     * correction has to be able to land on either row.
     */
    blockDisabled(row, s) {
        if (! row || this.sessionsOf(row).length === 1 || this.correcting(row)) return false;

        const slot = this.slotAt(row, s);
        if (slot && slot.in && ! slot.out) return false;

        return s !== (this.hourNow() < 12 ? 'AM' : 'PM');
    },

    /** The form, opened on what the chosen session holds. */
    loadForm() {
        const slot = this.child ? this.slotOf(this.child) : null;
        this.was = slot ? { ...slot } : null;
        this.codeIn = slot?.in_code ?? 0;
        this.noteIn = slot?.in_note || '';
        this.codeOut = slot?.out_code ?? 0;
        this.noteOut = slot?.out_note || '';
        this.inTime = this.timeValue(slot?.in);
        this.outTime = this.timeValue(slot?.out);
        this.error = '';
    },

    /**
     * Write one session's record and re-read the day from its sessions:
     * first in, last out — and no out at all while any session is open,
     * so a child out of the morning and into the afternoon is on premises.
     */
    setSlot(rowId, date, s, slot) {
        const row = this.rows[rowId];
        const onDay = { ...(row.bySession?.[date] ?? {}) };

        if (slot) onDay[s] = slot; else delete onDay[s];
        row.bySession = { ...(row.bySession ?? {}), [date]: onDay };

        const slots = this.sessionsOf(row).map(k => onDay[k]).filter(Boolean);

        if (! slots.length) {
            delete row.byDay[date];
        } else {
            const first = slots[0];
            const open = slots.some(k => ! k.out);
            const last = open ? null : slots[slots.length - 1];
            const before = row.byDay?.[date] ?? {};

            row.byDay[date] = {
                ...before,
                id: first.id, in: first.in, in_code: first.in_code, in_note: first.in_note,
                out: last?.out ?? null, out_code: last?.out_code ?? null, out_note: last?.out_note ?? null,
                // Every trip out and back across the sessions, as the server
                // reads them: the card counts these when it says how many
                // times the child has been clocked in today.
                trips: slots.flatMap(k => k.trips ?? []),
            };
        }

        this.rows = { ...this.rows };
    },
    /** The day's notes on the child, across the sessions. */
    commentCount(row) {
        return Object.values(row?.bySession?.[this.day] ?? {}).reduce((sum, slot) => sum + (slot.comments_count ?? 0), 0);
    },
    /** How many cards in the room have a comment on the day. */
    withCommentsCount() {
        return Object.values(this.rows)
            .filter(row => this.room === '' || row.room === this.room)
            .filter(row => this.commentCount(row) > 0)
            .length;
    },
    /** A note saved in the dialog: the card's count follows without a reload. */
    onCommentAdded(detail) {
        const row = this.rows[detail.childId];
        if (! row) return;
        this.rows = { ...this.rows, [detail.childId]: { ...row } };
        // The panel's list follows too: the row's notes are the source.
        this.dayComments = this.collectDayComments();
    },
    /**
     * Every comment on the day across the rows, newest first — the panel's
     * list. Read off the rows (which a save keeps in step) rather than the
     * list the server sent, so a note written a moment ago is at the top.
     */
    collectDayComments() {
        return Object.values(this.rows)
            .flatMap(row => Object.values(row.bySession?.[this.day] ?? {})
                .flatMap(slot => slot.comments ?? [])
                .map(c => ({ ...c, child_id: row.id, child: row.display, room: row.room })))
            .sort((a, b) => (b.at || '').localeCompare(a.at || '') || b.id - a.id);
    },
    /** The day's comments, in the room chosen. */
    latestComments() {
        return this.dayComments.filter(c => this.room === '' || c.room === this.room);
    },
    /** "1 child", "12 children" — never "1 children" (QA #13, 12 Nov 2026). */
    childCount(n) { return n + (n === 1 ? ' child' : ' children'); },
    /** "Today", or "Friday" for a day gone — the word the panel uses. */
    dayWord() {
        if (this.day === this.today) return 'Today';
        return new Date(this.day + 'T12:00:00').toLocaleDateString('en-US', { weekday: 'long' });
    },
    /** "Fri, Oct 16". */
    dayShort(iso) {
        return new Date(iso + 'T12:00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
    },
    /** The pill's calendar, opened by the press on the pill. */
    /** A press on the panel's list, or the log: the child, on their past comments, at that day. */
    openPast(childId, date, commentId = null) {
        this.openChild(childId);
        if (! this.child) return;
        this.showPast(date, commentId);
    },
    /*
     * In the building now — which only today can say. On a day gone an
     * arrival with no clock-out is not a child still here: it is a sign-out
     * nobody recorded, and it used to wear the green "Checked in" badge as
     * if they had never left (QA #7, 12 Nov 2026). See missingOut().
     */
    isIn(row) { const day = this.dayOf(row); return !! (this.day === this.today && day && day.in && ! day.out); },
    isOut(row) { const day = this.dayOf(row); return !! (day && day.out); },
    /** A day gone with an arrival and no departure: the sign-out was never recorded. */
    missingOut(row) {
        if (this.day === this.today) return false;
        return this.sessionsOf(row).some(s => { const slot = this.slotAt(row, s); return !! (slot && slot.in && ! slot.out); })
            || !! (this.dayOf(row)?.in && ! this.dayOf(row)?.out);
    },
    /**
     * "Fix sign-out": the day's own correcting form, with the Out time to
     * fill. The director's Edit switch is thrown for them — the same form
     * the switch opens (CheckInEditDayFlowTest walks it) — on the session
     * that is missing its clock-out, with the Out field focused.
     */
    fixSignOut() {
        if (! this.child || ! this.canAmend) return;
        const open = this.sessionsOf(this.child).find(s => { const slot = this.slotAt(this.child, s); return !! (slot && slot.in && ! slot.out); });
        this.editing = true;
        this.tab = 'today';
        if (open) this.session = open;
        this.presetCode();
        this.loadForm();
        this.$nextTick(() => document.getElementById('ci-out')?.focus());
    },
    stateOf(row) {
        const day = this.dayOf(row);
        if (this.day !== this.today) {
            // A day gone is read, not lived: what happened. "In 7:50a · Out 2:05p".
            if (! day) return 'No arrival';
            return 'In ' + day.in + (day.out ? ' · Out ' + day.out : ' · Missing sign-out');
        }
        // The latest in or out, and how many times today when more than
        // once: a child back from an appointment reads "In · 1:05p · 2nd
        // time", not the morning's arrival as if nothing happened between.
        const last = this.lastEntry(row);
        const times = this.dayEntries(row).length;
        const nth = times > 1 ? ' · ' + times + (times === 2 ? 'nd' : times === 3 ? 'rd' : 'th') + ' time' : '';
        if (this.isIn(row)) return 'In · ' + last.in + nth;
        if (this.isOut(row)) return 'Out · ' + last.out + nth;
        return 'Currently out';
    },

    /** In over enrolled, for one room or ('') the whole roll. */
    tally(room) {
        const rows = Object.values(this.rows).filter(row => room === '' || row.room === room);
        // Today, who is in now; on a day gone, who attended at all.
        const counted = this.day === this.today ? row => this.isIn(row) : row => !! this.dayOf(row)?.in;
        return {total: rows.length, in: rows.filter(counted).length};
    },

    openChild(id) {
        this.child = this.rows[id] ?? null;
        this.dialogOpen = this.child !== null;
        this.error = '';
        // Fresh every time: the day's tab, and the earlier comments
        // fetched again for this child when their tab is opened. A day
        // already gone opens on the comments — that is what it is for.
        this.resetPast();
        this.tab = 'today';
        if (this.child && this.readOnly()) this.showPast(this.day);

        // The register row the next press lands on. For a whole-day room,
        // the day; in Edit mode the cards above can switch it.
        this.session = this.nextStep(this.child).session;
        this.presetCode();

        // What the checks are now, so the form opens on them and Save only
        // lights up when something is actually different.
        this.loadForm();
    },

    closeChild() {
        // The child is left in place — see the dialog's x-if.
        this.dialogOpen = false;
        this.note = '';
        this.error = '';
        this.firstCommentOpen = false;
        this.firstComment = '';
        this.firstCommentDraft = '';
        this.tab = 'today';
        this.resetPast();
    },

    openFirstComment() {
        this.firstCommentDraft = this.firstComment;
        this.firstCommentOpen = true;
        this.$nextTick(() => this.$refs.firstComment?.focus());
    },

    /** Keep the words for the clock-in and fold the box away. */
    saveFirstComment() {
        if (this.firstCommentDraft.trim() === '') return;
        this.firstComment = this.firstCommentDraft.trim();
        this.firstCommentOpen = false;
    },

    /** Drop what was typed since the box opened. */
    cancelFirstComment() {
        this.firstCommentDraft = '';
        this.firstCommentOpen = false;
    },

    /**
     * Clock the open child in or out, with the code chosen.
     *
     * The same two endpoints the sheet presses — an arrival books the child's
     * first session and takes the arrival check; a departure stamps now and
     * takes the leaving check — so a card and a cell can never disagree.
     */
    async clockChild() {
        if (! this.child || this.saving) return;

        const code = Number(this.code);

        if (this.needsNote(code) && ! this.note.trim()) {
            this.error = 'That code needs a short note saying what was seen.';

            return;
        }

        const row = this.child;
        // On the chosen block — AM or PM, or the day — what it holds decides:
        // out while it is open, back in once it is closed, else in.
        const day = this.slotOf(row);
        const leaving = this.slotIn(row);
        // Clocked out already: back in, keeping the out on the record.
        const returning = ! leaving && this.slotOut(row);

        this.saving = true;
        this.error = '';

        // Words typed in the comment box above and not yet saved with its
        // own Save go in with the clock, the way the first clock-in's do —
        // pressing Clock out used to drop them (QA #36, 12 Nov 2026).
        const comment = leaving || returning ? this.pendingComment() : this.firstComment.trim();

        try {
            const response = await window.postJson(
                leaving ? '/check-in/' + day.id + '/out' : (returning ? '/check-in/' + day.id + '/back' : '/check-in'),
                leaving || returning
                    ? { health_code: code, health_note: this.note.trim() || null, comment_body: comment || null }
                    : { child_id: row.id, session: this.session, health_code: code, health_note: this.note.trim() || null, comment_body: this.firstComment.trim() || null },
            );
            const data = await response.json().catch(() => ({}));

            if (! response.ok) {
                this.error = Object.values(data.errors ?? {}).flat()[0] || data.message || 'That could not be saved.';

                return;
            }

            this.setSlot(row.id, this.today, this.session, {
                id: data.attendance_id, session: this.session,
                in: data.in_at, in_code: data.health_in, in_note: data.health_in_note,
                out: data.out_at, out_code: data.health_out, out_note: data.health_out_note,
                trips: data.trips ?? [],
                comments: data.comments ?? [], comments_count: data.comments_count ?? 0,
            });
            // A note that went in with the clock is on the row now; the
            // panel's list reads the rows.
            if (comment) this.dayComments = this.collectDayComments();

            this.closeChild();
            const which = this.sessionsOf(row).length > 1 ? ' (' + this.sessionName(this.session) + ')' : '';
            const at = returning ? this.latestIn({ in: data.in_at, trips: data.trips ?? [] }) : data.in_at;
            this.toast = row.display + (leaving ? ' clocked out at ' + data.out_at : (returning ? ' clocked in again at ' + at : ' clocked in at ' + at)) + which;
            clearTimeout(this.toastTimer);
            this.toastTimer = setTimeout(() => { this.toast = ''; }, 4500);
        } catch {
            this.error = 'That could not be saved. Check the connection and try again.';
        } finally {
            this.saving = false;
        }
    },

    /**
     * What is typed in the dialog's comment box and not yet saved, or ''.
     *
     * The box is its own component (attendanceComments); its words are
     * read off it rather than kept twice. Only while it is open — a box
     * closed with Cancel has nothing to send.
     */
    pendingComment() {
        try {
            const box = document.querySelector('[data-card-dialog] [data-attendance-comments]');
            const data = box && window.Alpine ? window.Alpine.$data(box) : null;
            return data && data.open === true ? String(data.body || '').trim() : '';
        } catch {
            return '';
        }
    },

    /** Whether one child's four-line block is on screen. */
    shows(room, haystack) {
        if (this.room && room !== this.room) return false;

        const needle = this.search.trim().toLowerCase();

        return ! needle || haystack.toLowerCase().includes(needle);
    },

    get counts() {
        let inNow = 0, sick = 0;

        Object.values(this.rows).forEach(row => {
            const day = row.byDay?.[this.today];

            if (! day) return;

            // In the building now: arrived and not gone. A child checked out
            // (picked up, or off to school) is not "in" — the cards, the
            // dashboard and the floor plan all count it so (QA, 19 Nov 2026:
            // School Age read 9 here while 8 were in the room). The day's
            // "out" stays empty while any session is still open.
            if (day.in && ! day.out) inNow++;

            if ((day.in_code !== null && day.in_code !== 0)
                || (day.out_code !== null && day.out_code !== 0)) sick++;
        });

        return { in: inNow, sick };
    },

    roomCount(room) {
        return Object.values(this.rows)
            .filter(row => row.room === room && row.byDay?.[this.today]?.in && ! row.byDay?.[this.today]?.out)
            .length;
    },

    /**
     * One of today's cells.
     *
     * Built as a string rather than as markup, so a save can replace it by
     * reassigning the row — the same reason the register's boxes are strings.
     */
    /**
     * Whether a day can be written to from here.
     *
     * Today is everybody's. A day already gone is the director's, and only
     * while the screen is in Edit — the same two-step the register uses, and
     * for the same reason: on a grid this wide the commonest mistake is the
     * column next to the one you meant.
     *
     * Checked again on the server, which is what actually decides it.
     */
    open(date) {
        return date === this.today || (this.canAmend && this.editing);
    },

    /** A sheet cell's classes: today's column picked out, weekends greyed. */
    sheetTd(date) {
        return 'border border-slate-200 dark:border-white/10 px-2 py-1.5 text-center tabular-nums'
            + (date === this.today ? ' bg-sky-50/50 dark:bg-sky-500/5' : (this.sheetWeekend.includes(date) ? ' bg-slate-100 dark:bg-slate-800' : ''));
    },

    cell(childId, date, key, isCode) {
        const day = this.rows[childId]?.byDay?.[date] ?? null;
        const value = day ? day[key] : null;
        const live = this.open(date);

        if (isCode) {
            // A code needs an arrival to hang off, and a leaving code needs a
            // departure. Anything else is a press that would be refused.
            const ready = day && (key === 'in_code' ? day.in : day.out);

            if (! ready) return '';

            const cls = value === null ? 'att-chip-none' : (value === 0 ? 'att-chip-ok' : 'att-chip-sick');

            if (! live) {
                return '<span class="att-chip att-chip-locked ' + cls + '">' + (value === null ? '' : value) + '</span>';
            }

            return '<button type="button" class="att-chip ' + cls + '" data-act="' + key + '" data-child="' + childId + '" data-date="' + date + '">'
                + (value === null ? '' : value) + '</button>';
        }

        /*
         * The register's own three states, so the two screens read as one app:
         * a dashed sky box is expected-not-arrived, a solid emerald one is a
         * time that was recorded. See "The attendance cell" in app.css.
         */
        /*
         * A recorded time reads as a time — the same plain figure the month
         * sheet prints, in the register's emerald. Only the cells still to be
         * filled are drawn as something to press, and they are the size of the
         * chip below them rather than the width of the column.
         */
        if (value) return '<span class="att-mark att-mark-time">' + value + '</span>';

        // A day nobody can write to shows nothing where nothing happened.
        if (! live) return '';

        if (key === 'in') {
            /*
             * Booked today and not here yet is the cell somebody is looking
             * for, so it is the one that is drawn boldly. A child who was
             * never booked today still gets a cell — they may well walk in —
             * but a quiet one, or sixty of them would bury the dozen that
             * are actually outstanding.
             */
            const booked = this.rows[childId]?.booked?.[date];

            return '<button type="button" class="att-mark att-mark-todo' + (booked ? '' : ' att-mark-spare') + '"'
                + ' data-act="check-in" data-child="' + childId + '" data-date="' + date + '"'
                + ' title="' + (booked ? 'Booked in today — not arrived yet' : 'Not booked today — check in anyway') + '"'
                + ' aria-label="Check in">' + (booked ? 'in' : '+') + '</button>';
        }

        // Out: only offered once the child is actually here.
        if (! day || ! day.in) return '';

        return '<button type="button" class="att-mark att-mark-todo" data-act="check-out" data-child="' + childId + '" data-date="' + date + '" aria-label="Check out">out</button>';
    },

    /**
     * Every press in the sheet's today column, caught once on the root.
     *
     * Bound as @click on the root element rather than attached in init(): it
     * is the same delegation the register uses, and it needs no magic
     * property to find the element it is on.
     */
    onRootClick(event) {
        const button = event.target.closest('[data-act]');

        if (! button) return;

        event.stopPropagation();

        this.ask(Number(button.dataset.child), button.dataset.date, button.dataset.act, button);
    },

    ask(childId, date, act, anchor) {
        const row = this.rows[childId];
        const day = this.rows[childId]?.byDay?.[date] ?? null;
        const box = anchor.getBoundingClientRect();

        const direction = (act === 'check-out' || act === 'out_code') ? 'out' : 'in';

        this.error = '';
        this.note = (day ? (direction === 'out' ? day.out_note : day.in_note) : '') || '';
        this.picker = {
            childId,
            date,
            act,
            direction,
            name: row.name,
            title: {
                'check-in': 'Checking in — ' + row.name,
                'check-out': 'Checking out — ' + row.name,
                'in_code': 'Arrival check — ' + row.name,
                'out_code': 'Leaving check — ' + row.name,
            }[act],
            current: day ? (direction === 'out' ? day.out_code : day.in_code) : null,
            // Named where it is not today, so nobody corrects the wrong
            // column on a grid thirty wide.
            when: date === this.today ? '' : ' · ' + date,
            top: box.bottom + window.scrollY + 6,
            left: Math.min(box.left + window.scrollX, window.innerWidth - 320),
        };
    },

    closePicker() {
        this.picker = null;
        this.note = '';
        this.error = '';
    },

    needsNote(code) {
        return !! this.codes.find(entry => entry.code === code)?.requires_note;
    },

    async save(code) {
        if (! this.picker || this.saving) return;

        if (this.needsNote(code) && ! this.note.trim()) {
            this.error = 'That code needs a short note saying what was seen.';

            return;
        }

        const { childId, date, act } = this.picker;
        const row = this.rows[childId];
        const day = this.rows[childId]?.byDay?.[date] ?? null;

        this.saving = true;
        this.error = '';

        try {
            /*
             * Today goes to the door endpoints, which stamp the hour as well
             * as the code. A day already gone goes to the health endpoint,
             * which changes the code and nothing else — the times on a past
             * day are the register's to correct, because that is where a
             * changed time is written to attendance_amendments.
             *
             * That endpoint is also the one that knows a past day is the
             * director's, so a teacher with a stale tab is refused there.
             */
            const past = date !== this.today;

            if (past && ! day) {
                this.error = 'There is no arrival on that day to attach a check to. Record it on the attendance register first.';

                return;
            }

            const url = past
                ? '/check-in/' + day.id + '/health'
                : (act === 'check-in'
                    ? '/check-in'
                    : '/check-in/' + day.id + (act === 'check-out' || act === 'out_code' ? '/out' : '/in'));

            const body = past
                ? { direction: this.picker.direction, code, note: this.note.trim() || null }
                : (act === 'check-in'
                    ? { child_id: childId, session: row.session, health_code: code, health_note: this.note.trim() || null }
                    : { health_code: code, health_note: this.note.trim() || null });

            const response = await window.postJson(url, body);
            const data = await response.json().catch(() => ({}));

            if (! response.ok) {
                this.error = data?.message || 'That could not be saved.';

                return;
            }

            if (past) {
                // The health endpoint answers about the one code it changed.
                const updated = { ...day };

                if (data.direction === 'out') {
                    updated.out_code = data.code;
                    updated.out_note = data.note;
                } else {
                    updated.in_code = data.code;
                    updated.in_note = data.note;
                }

                this.rows[childId].byDay[date] = updated;
            } else {
                this.rows[childId].byDay[date] = {
                    id: data.attendance_id,
                    in: data.in_at,
                    in_code: data.health_in,
                    in_note: data.health_in_note,
                    out: data.out_at,
                    out_code: data.health_out,
                    out_note: data.health_out_note,
                    trips: data.trips ?? [],
                };
            }

            this.rows = { ...this.rows };
            this.closePicker();
        } catch {
            this.error = 'That could not be saved. Check the connection and try again.';
        } finally {
            this.saving = false;
        }
    },
}}
</script>
@endsection
