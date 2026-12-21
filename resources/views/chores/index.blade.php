@extends('layouts.app')
@section('title', 'Chores')
@section('content')
{{-- The day's chores — redesign (Jordan, 17 Dec 2026, from the "Chores —
     redesign" mock). A Chores login lands here: tap a job to tick it done,
     tap again to take the tick back; the tick keeps who and when. The
     director writes the list (Add a chore, the bin) and can step back a day,
     read-only. Filters are client-side; every change is a form post. --}}
@php($areaTones = [
    'bg-sky-50 text-sky-700 ring-sky-200 dark:bg-sky-500/10 dark:text-sky-200 dark:ring-sky-500/30',
    'bg-amber-50 text-amber-700 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-500/30',
    'bg-rose-50 text-rose-700 ring-rose-200 dark:bg-rose-500/10 dark:text-rose-200 dark:ring-rose-500/30',
    'bg-emerald-50 text-emerald-700 ring-emerald-200 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-500/30',
    'bg-violet-50 text-violet-700 ring-violet-200 dark:bg-violet-500/10 dark:text-violet-200 dark:ring-violet-500/30',
    'bg-teal-50 text-teal-700 ring-teal-200 dark:bg-teal-500/10 dark:text-teal-200 dark:ring-teal-500/30',
])
{{-- The usual areas each keep their own colour; any other is given one by its name. --}}
@php($tone = fn (?string $area) => $areaTones[($i = array_search($area, \App\Models\Chore::AREAS, true)) !== false ? $i : abs(crc32(strtolower((string) $area))) % count($areaTones)])
@php($total = $chores->count())
@php($left = $total - $done)

<div x-data="{ filter: 'all' }" data-chores-page>
    {{-- Header: eyebrow, title, the line under it, and the day pill. --}}
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-indigo-600 dark:text-indigo-400">{{ $appName }} · Daily jobs</p>
            <h1 class="mt-1 text-2xl font-bold tracking-tight">Chores</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Tap a job when it's done. Everyone on shift sees the same list.</p>
        </div>
        <div class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-white px-1.5 py-1 text-sm font-semibold shadow-sm dark:border-slate-700 dark:bg-slate-900" data-chores-day>
            @if($prevDay)
                <a href="{{ route('chores.index', ['date' => $prevDay->toDateString()]) }}" class="rounded-full p-1.5 text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800" aria-label="The day before">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 18l-6-6 6-6"/></svg></a>
            @endif
            <span class="px-2">{{ $isToday ? 'Today' : $day->format('l') }} · {{ $day->format('M j') }}</span>
            @if($nextDay)
                <a href="{{ $nextDay->isToday() ? route('chores.index') : route('chores.index', ['date' => $nextDay->toDateString()]) }}" class="rounded-full p-1.5 text-slate-500 hover:bg-slate-100 dark:hover:bg-slate-800" aria-label="The day after">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l6 6-6 6"/></svg></a>
            @elseif($canManage)
                <span class="p-1.5 text-slate-300 dark:text-slate-600" aria-hidden="true"><svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 6l6 6-6 6"/></svg></span>
            @endif
        </div>
    </div>

    <div class="mt-6 grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_300px]">
        {{-- The list --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900" data-chores-list>
            <div class="flex items-baseline justify-between gap-3">
                <h2 class="text-lg font-bold" data-chores-summary>{{ $done }} of {{ $total }} done</h2>
                <span class="text-xs font-semibold text-indigo-600 dark:text-indigo-400">
                    @if($isToday){{ $left === 0 && $total > 0 ? 'All done' : $left.' still to do' }}@else Looking back, read-only @endif
                </span>
            </div>
            <div class="mt-3 h-2 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $total }}" aria-valuenow="{{ $done }}" aria-label="Chores done">
                <div class="h-full rounded-full bg-emerald-500 transition-all" style="width: {{ $total ? round($done / $total * 100) : 0 }}%"></div>
            </div>

            {{-- Filters --}}
            <div class="mt-4 flex flex-wrap gap-2 text-xs font-semibold" role="group" aria-label="Show">
                @foreach(['all' => ['All', $total], 'todo' => ['To do', $left], 'done' => ['Done', $done]] as $key => [$label, $count])
                    <button type="button" @click="filter = '{{ $key }}'" :aria-pressed="filter === '{{ $key }}'"
                            :class="filter === '{{ $key }}' ? 'border-sky-300 bg-sky-50 text-sky-800 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-200' : 'border-slate-200 text-slate-600 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800'"
                            class="rounded-full border px-3 py-1.5" data-chores-filter="{{ $key }}">{{ $label }} <span class="font-normal">{{ $count }}</span></button>
                @endforeach
            </div>

            <ul class="mt-3 divide-y divide-slate-100 dark:divide-slate-800">
                @forelse($chores as $chore)
                    @php($check = $checks->get($chore->id))
                    {{-- The director can edit a job — its name and where — in place (17 Dec 2026). --}}
                    @php($editing = $canManage && (int) old('editing_chore') === $chore->id)
                    <li x-data="{ editing: {{ $editing ? 'true' : 'false' }} }" x-show="filter === 'all' || filter === '{{ $check ? 'done' : 'todo' }}'" class="py-3" data-chore="{{ $chore->id }}" data-done="{{ $check ? '1' : '0' }}">
                        <div x-show="!editing" class="flex items-center gap-3">
                            @if($isToday)
                                <form method="POST" action="{{ route('chores.toggle', $chore) }}" class="m-0 flex min-w-0 flex-1 items-center gap-3">
                                    @csrf
                                    <button type="submit" aria-pressed="{{ $check ? 'true' : 'false' }}" aria-label="{{ $check ? 'Mark '.$chore->name.' not done' : 'Mark '.$chore->name.' done' }}"
                                            class="flex h-6 w-6 shrink-0 items-center justify-center rounded-md border-2 {{ $check ? 'border-emerald-500 bg-emerald-500 text-white' : 'border-slate-300 hover:border-emerald-400 dark:border-slate-600' }}">
                                        @if($check)<svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>@endif
                                    </button>
                                    <button type="submit" class="min-w-0 flex-1 text-left" tabindex="-1" aria-hidden="true">
                                        @include('chores.partials.row-text')
                                    </button>
                                </form>
                            @else
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-md border-2 {{ $check ? 'border-emerald-500 bg-emerald-500 text-white' : 'border-slate-200 dark:border-slate-700' }}">
                                    @if($check)<svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>@endif
                                </span>
                                <div class="min-w-0 flex-1">@include('chores.partials.row-text')</div>
                            @endif
                            @if($canManage)
                                <button type="button" @click="editing = true; $nextTick(() => $refs.name.focus())" class="text-slate-500 hover:text-sky-700 dark:hover:text-sky-300" aria-label="Edit {{ $chore->name }}" title="Edit" data-chore-edit>
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 013 3L7 19l-4 1 1-4 12.5-12.5z"/></svg>
                                </button>
                                {{-- Asks in place (QA, 17 Dec 2026); days it was done stay recorded. --}}
                                <x-inline-confirm :action="route('chores.destroy', $chore)" label="Remove {{ $chore->name }}" prompt="Take it off the list?" :icon="true" data-chore-remove />
                            @endif
                        </div>
                        @if($canManage)
                            @php($bag = $errors->getBag('chore'.$chore->id))
                            <form x-show="editing" x-cloak method="POST" action="{{ route('chores.update', $chore) }}" @keydown.escape="editing = false"
                                  x-data="{ area: @js($editing ? old('area') : $chore->area) }" class="rounded-xl bg-slate-50 p-3 dark:bg-night-800/60" data-chore-edit-form>
                                @csrf @method('PUT')
                                <input type="hidden" name="editing_chore" value="{{ $chore->id }}">
                                <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300" for="chore-{{ $chore->id }}-name">Job</label>
                                <input id="chore-{{ $chore->id }}-name" x-ref="name" name="name" required maxlength="120" value="{{ $editing ? old('name') : $chore->name }}"
                                       class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-900">
                                @foreach($bag->get('name') as $message)<p class="mt-1 text-xs text-rose-600" role="alert">{{ $message }}</p>@endforeach
                                <p class="mt-2 text-xs font-semibold text-slate-600 dark:text-slate-300" id="chore-{{ $chore->id }}-where">Where</p>
                                <input type="hidden" name="area" :value="area">
                                <div class="mt-1.5 flex flex-wrap gap-2" role="radiogroup" aria-labelledby="chore-{{ $chore->id }}-where">
                                    @foreach($areas as $area)
                                        <button type="button" role="radio" @click="area = area === @js($area) ? '' : @js($area)" :aria-checked="area === @js($area)"
                                                :class="area === @js($area) ? 'border-sky-300 bg-sky-50 text-sky-800 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-200' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300'"
                                                class="rounded-full border px-3 py-1 text-xs font-semibold">{{ $area }}</button>
                                    @endforeach
                                </div>
                                <div class="mt-3 flex items-center gap-3">
                                    <button type="submit" class="rounded-full bg-[#1b5e91] px-4 py-1.5 text-sm font-semibold text-white hover:bg-[#164e79]" data-chore-save>Save</button>
                                    <button type="button" @click="editing = false" class="text-sm font-semibold text-slate-600 dark:text-slate-300">Cancel</button>
                                </div>
                            </form>
                        @endif
                    </li>
                @empty
                    <li class="py-6 text-sm text-slate-500">No chores on the list yet.{{ $canManage ? ' Add the first one on the right.' : ' Ask the director to add them.' }}</li>
                @endforelse
            </ul>
            @if($total > 0)
                <p x-show="filter === 'todo' && {{ $left }} === 0" x-cloak class="py-6 text-sm text-slate-500">Nothing left to do. Nice work.</p>
                <p x-show="filter === 'done' && {{ $done }} === 0" x-cloak class="py-6 text-sm text-slate-500">Nothing ticked yet today.</p>
            @endif
        </section>

        <div class="flex flex-col gap-5">
            {{-- Add a chore: the director's. --}}
            @if($canManage)
                <form method="POST" action="{{ route('chores.store') }}" x-data="{ area: @js(old('editing_chore') ? $areas->first() : old('area', $areas->first())) }"
                      class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900" data-chore-add>
                    @csrf
                    <h2 class="font-bold">Add a chore</h2>
                    <label class="mt-3 block text-xs font-semibold text-slate-600 dark:text-slate-300" for="chore-name">Job</label>
                    <input id="chore-name" name="name" required maxlength="120" value="{{ old('editing_chore') ? '' : old('name') }}" placeholder="e.g. Mop the kitchen floor"
                           class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm dark:border-slate-700 dark:bg-slate-800">
                    <x-input-error :messages="$errors->get('name')" />
                    <p class="mt-3 text-xs font-semibold text-slate-600 dark:text-slate-300" id="chore-where">Where</p>
                    <input type="hidden" name="area" :value="area">
                    <div class="mt-1.5 flex flex-wrap gap-2" role="radiogroup" aria-labelledby="chore-where">
                        @foreach($areas as $area)
                            <button type="button" role="radio" @click="area = area === @js($area) ? '' : @js($area)" :aria-checked="area === @js($area)"
                                    :class="area === @js($area) ? 'border-sky-300 bg-sky-50 text-sky-800 dark:border-sky-500/40 dark:bg-sky-500/10 dark:text-sky-200' : 'border-slate-200 text-slate-600 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800'"
                                    class="rounded-full border px-3 py-1 text-xs font-semibold" data-chore-area="{{ $area }}">{{ $area }}</button>
                        @endforeach
                    </div>
                    <button type="submit" class="mt-4 w-full rounded-full bg-[#1b5e91] px-4 py-2.5 text-sm font-semibold text-white hover:bg-[#164e79]">Add to the list</button>
                    <p class="mt-2 text-[11px] text-slate-500">It stays on the list every day until you take it off.</p>
                </form>
            @endif

            {{-- By area --}}
            @if($byArea->isNotEmpty())
                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-700 dark:bg-slate-900" data-chores-by-area>
                    <h2 class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-500">By area</h2>
                    <ul class="mt-3 flex flex-col gap-3">
                        @foreach($byArea as $area => $count)
                            <li data-area="{{ $area }}">
                                <div class="flex justify-between text-xs"><span class="font-semibold">{{ $area }}</span><span class="text-slate-500">{{ $count['done'] }}/{{ $count['total'] }}</span></div>
                                <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800"><div class="h-full rounded-full bg-emerald-500" style="width: {{ $count['total'] ? round($count['done'] / $count['total'] * 100) : 0 }}%"></div></div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </div>
</div>
@endsection
