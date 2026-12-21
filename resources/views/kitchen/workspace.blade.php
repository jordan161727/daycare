@extends('layouts.app')
@section('title', 'Kitchen')
@section('content')
{{-- The Kitchen page (Dec 2026, KitchenController): where the Kitchen role
     lands. Today's meals, the allergy list from the children's records, the
     fridge log and the stock list. Inline styles, like the Chores page. --}}
@php($box = 'border: 1px solid #e7e9f0; border-radius: 14px; overflow: hidden;')
@php($inp = 'border: 1px solid #e7e9f0; border-radius: 10px; padding: 8px 10px; font-weight: 400;')
@php($btn = 'background: #1b5e91; color: #fff; font-weight: 600; border-radius: 10px; padding: 9px 16px;')
<x-page-header title="Kitchen" subtitle="Today's meals, allergies, fridge temperatures and stock."/>

<div style="margin-top: 20px; display: flex; flex-direction: column; gap: 22px; max-width: 900px;">
    @if(session('warning'))<div style="border-radius: 12px; padding: 10px 14px; font-weight: 600; background: #fef3c7; color: #92400e;" role="alert" data-flash-warning>{{ session('warning') }}</div>@endif
    @if(session('success'))<div style="border-radius: 12px; padding: 10px 14px; font-weight: 600; background: #dcfce7; color: #166534;" data-flash>{{ session('success') }}</div>@endif

    {{-- Meals and snacks --}}
    <section data-kitchen-meals>
        <h2 style="font-size: 17px; font-weight: 700; margin: 0 0 4px;">Meals and snacks</h2>
        <p style="font-size: 13.5px; margin: 0 0 10px;" class="text-slate-500">{{ $meals->whereNotNull('served_at')->count() }} of {{ count(\App\Models\KitchenMeal::SLOTS) }} served · {{ $day->format('l, M j, Y') }}</p>
        <div style="{{ $box }}" class="bg-white dark:bg-slate-900 dark:!border-slate-700">
            @foreach(\App\Models\KitchenMeal::SLOTS as $slot => $label)
                @php($meal = $meals->get($slot))
                @php($served = $meal?->served_at)
                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 12px 16px; {{ $loop->first ? '' : 'border-top: 1px solid #f0f1f5;' }}" data-meal="{{ $slot }}" data-served="{{ $served ? '1' : '0' }}">
                    @if($canEdit)
                        <form method="POST" action="{{ route('kitchen.meals.served', $slot) }}" style="margin: 0;">
                            @csrf
                            <button type="submit" aria-pressed="{{ $served ? 'true' : 'false' }}" aria-label="{{ $served ? 'Mark '.$label.' not served' : 'Mark '.$label.' served' }}"
                                    style="width: 34px; height: 34px; border-radius: 10px; border: 2px solid {{ $served ? '#16a34a' : '#cbd5e1' }}; background: {{ $served ? '#16a34a' : 'transparent' }}; color: #fff; font-weight: 800; font-size: 18px; line-height: 1;">{{ $served ? '✓' : '' }}</button>
                        </form>
                    @else
                        <span style="width: 34px; text-align: center; font-weight: 800; color: {{ $served ? '#16a34a' : '#94a3b8' }};">{{ $served ? '✓' : '—' }}</span>
                    @endif
                    <div style="flex: 1 1 160px; min-width: 0;">
                        <div style="font-weight: 600; font-size: 15px;">{{ $label }}</div>
                        <div style="font-size: 12.5px;" class="text-slate-500">@if($served)Served by {{ $meal->server?->name ?? 'staff' }} at {{ $served->format('g:i A') }}@else Not served yet @endif</div>
                    </div>
                    @if($canEdit)
                        <form method="POST" action="{{ route('kitchen.meals.update', $slot) }}" style="margin: 0; display: flex; gap: 8px; flex: 2 1 260px;">
                            @csrf @method('PUT')
                            <input name="menu" maxlength="200" value="{{ $meal?->menu }}" placeholder="What's on the menu" aria-label="{{ $label }} menu" style="{{ $inp }} flex: 1; min-width: 0;" class="bg-white dark:bg-slate-800">
                            <button type="submit" style="font-size: 13px; font-weight: 600; text-decoration: underline;">Save</button>
                        </form>
                    @else
                        <div style="flex: 2 1 260px; font-size: 14px;">{{ $meal?->menu ?: '—' }}</div>
                    @endif
                </div>
            @endforeach
        </div>
    </section>

    {{-- Allergies, read-only, from the children's records --}}
    <section data-kitchen-allergies>
        <h2 style="font-size: 17px; font-weight: 700; margin: 0 0 4px;">Allergies and medical alerts</h2>
        <p style="font-size: 13.5px; margin: 0 0 10px;" class="text-slate-600 dark:text-slate-300">
            {{ $allergies['total'] }} {{ $allergies['total'] === 1 ? 'child' : 'children' }} on today's roll with an alert{{ $allergies['severe'] ? ' · '.$allergies['severe'].' severe' : '' }}. From the children's records; change them there.
            <button type="button" onclick="window.print()" style="margin-left: 10px; font-weight: 600; text-decoration: underline;">Print</button>
        </p>
        <div style="display: flex; flex-direction: column; gap: 12px;">
            @include('kitchen.partials.allergies', ['rooms' => $allergies['rooms']])
        </div>
    </section>

    {{-- Fridge log --}}
    <section data-kitchen-fridge>
        <h2 style="font-size: 17px; font-weight: 700; margin: 0 0 4px;">Fridge temperatures</h2>
        <p style="font-size: 13.5px; margin: 0 0 10px;" class="text-slate-500">In °F. Safe: a fridge at {{ (int) \App\Models\FridgeLog::FRIDGE_MAX }}° or below, a freezer at {{ (int) \App\Models\FridgeLog::FREEZER_MAX }}° or below.</p>
        @if($canEdit)
            <form method="POST" action="{{ route('kitchen.fridge.store') }}" style="{{ $box }} padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin-bottom: 10px;" class="bg-white dark:bg-slate-900 dark:!border-slate-700" data-fridge-form>
                @csrf
                <label style="flex: 1 1 150px; font-size: 13px; font-weight: 600;">Fridge or freezer
                    <input name="fridge" required maxlength="60" list="fridge-names" value="{{ old('fridge', $fridges->first()) }}" style="{{ $inp }} display: block; width: 100%; margin-top: 4px;" class="bg-white dark:bg-slate-800">
                    <datalist id="fridge-names">@foreach($fridges as $f)<option value="{{ $f }}">@endforeach</datalist>
                </label>
                <label style="flex: 0 1 120px; font-size: 13px; font-weight: 600;">Reading °F
                    <input name="temperature" required type="number" step="0.1" inputmode="decimal" value="{{ old('temperature') }}" style="{{ $inp }} display: block; width: 100%; margin-top: 4px;" class="bg-white dark:bg-slate-800">
                </label>
                <label style="flex: 2 1 180px; font-size: 13px; font-weight: 600;">Note (optional)
                    <input name="note" maxlength="200" value="{{ old('note') }}" style="{{ $inp }} display: block; width: 100%; margin-top: 4px;" class="bg-white dark:bg-slate-800">
                </label>
                <button type="submit" style="{{ $btn }}">Log reading</button>
                @unless(old('reading_id'))<x-input-error :messages="$errors->get('temperature')" />@endunless
            </form>
        @endif
        <div style="{{ $box }}" class="bg-white dark:bg-slate-900 dark:!border-slate-700">
            {{-- Correct and Remove (QA, 17 Dec 2026): the director, or whoever
                 logged it, that day (FridgeLog::changeableBy). Both need a
                 reason; nothing is lost — see the history below. --}}
            @forelse($readings as $r)
                @php($mayChange = $r->changeableBy(auth()->user(), $role))
                <div x-data="{ fixing: {{ $errors->any() && (int) old('reading_id') === $r->id ? 'true' : 'false' }} }" style="padding: 10px 16px; font-size: 14px; {{ $loop->first ? '' : 'border-top: 1px solid #f0f1f5;' }}" data-fridge-reading="{{ $r->id }}" data-out-of-range="{{ $r->isOutOfRange() ? '1' : '0' }}">
                    <div class="flex flex-wrap items-center gap-3">
                        <b style="width: 70px; color: {{ $r->isOutOfRange() ? '#b91c1c' : 'inherit' }};">{{ number_format($r->temperature, 1) }}°F</b>
                        <span style="flex: 1;">{{ $r->fridge }}@if($r->isOutOfRange()) <span style="color: #b91c1c; font-weight: 700;">· too warm</span>@endif @if($r->note)<span class="text-slate-500"> · {{ $r->note }}</span>@endif
                            @if($r->changes->isNotEmpty())<span style="font-size: 12px; font-weight: 700; color: #1e40af; background: #dbeafe; border-radius: 999px; padding: 2px 8px; margin-left: 4px;" data-fridge-corrected>Corrected</span>@endif</span>
                        <span class="text-slate-500" style="font-size: 12.5px;">{{ $r->logged_at->format('g:i A') }} · {{ $r->user?->name ?? 'staff' }}</span>
                        @if($mayChange)
                            <button type="button" x-show="!fixing" @click="fixing = true" style="font-size: 12.5px; font-weight: 600;" class="text-slate-500 hover:text-slate-800 dark:hover:text-slate-100" data-fridge-correct>Correct</button>
                            <x-inline-confirm :action="route('kitchen.fridge.destroy', $r)" prompt="Remove this reading?" :reason="true" data-fridge-remove />
                        @endif
                    </div>
                    @if($mayChange)
                        <form x-show="fixing" x-cloak method="POST" action="{{ route('kitchen.fridge.update', $r) }}" class="mt-2 flex flex-wrap items-end gap-2" data-fridge-correct-form>
                            @csrf @method('PATCH')
                            <input type="hidden" name="reading_id" value="{{ $r->id }}">
                            <label style="font-size: 12.5px; font-weight: 600;">Fridge or freezer<input name="fridge" required maxlength="60" value="{{ old('reading_id') == $r->id ? old('fridge') : $r->fridge }}" style="{{ $inp }} display: block; width: 150px; margin-top: 2px;" class="bg-white dark:bg-slate-800"></label>
                            <label style="font-size: 12.5px; font-weight: 600;">°F<input name="temperature" required type="number" step="0.1" min="-40" max="80" value="{{ old('reading_id') == $r->id ? old('temperature') : $r->temperature }}" style="{{ $inp }} display: block; width: 90px; margin-top: 2px;" class="bg-white dark:bg-slate-800"></label>
                            <label style="font-size: 12.5px; font-weight: 600;">Note<input name="note" maxlength="200" value="{{ old('reading_id') == $r->id ? old('note') : $r->note }}" style="{{ $inp }} display: block; width: 150px; margin-top: 2px;" class="bg-white dark:bg-slate-800"></label>
                            <label style="font-size: 12.5px; font-weight: 600; flex: 1 1 180px;">Why the correction? (required)<input name="reason" required maxlength="200" value="{{ old('reading_id') == $r->id ? old('reason') : '' }}" style="{{ $inp }} display: block; width: 100%; margin-top: 2px;" class="bg-white dark:bg-slate-800"></label>
                            <button type="submit" style="{{ $btn }} padding: 7px 14px;">Save correction</button>
                            <button type="button" @click="fixing = false" style="font-size: 13px; font-weight: 600;" class="text-slate-600 dark:text-slate-300">Cancel</button>
                            @if(old('reading_id') == $r->id)<div class="w-full"><x-input-error :messages="$errors->get('temperature')" /><x-input-error :messages="$errors->get('reason')" /><x-input-error :messages="$errors->get('fridge')" /></div>@endif
                        </form>
                    @endif
                </div>
            @empty
                <p style="font-size: 14px; padding: 14px 16px; margin: 0;" class="text-slate-500">No readings yet today.</p>
            @endforelse
        </div>
        @if($fridgeChanges->isNotEmpty())
            {{-- Every correction and removal today: who, when, the old value and why. --}}
            <details style="margin-top: 10px; font-size: 13px;" data-fridge-history>
                <summary style="cursor: pointer; font-weight: 600;">Changes to today's readings ({{ $fridgeChanges->count() }})</summary>
                <ul style="margin: 8px 0 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 6px;">
                    @foreach($fridgeChanges as $c)
                        <li class="text-slate-600 dark:text-slate-300" data-fridge-change="{{ $c->action }}">
                            <b>{{ $c->created_at->format('g:i A') }}</b> · {{ $c->user?->name ?? 'staff' }}
                            {{ $c->action === 'removed' ? 'removed' : 'corrected' }} the {{ $c->reading?->logged_at?->format('g:i A') }} reading:
                            {{ $c->old_fridge }} {{ number_format($c->old_temperature, 1) }}°F{{ $c->action === 'corrected' ? ' → '.$c->new_fridge.' '.number_format($c->new_temperature, 1).'°F' : '' }}
                            — “{{ $c->reason }}”
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </section>

    {{-- Stock --}}
    <section data-kitchen-stock>
        <h2 style="font-size: 17px; font-weight: 700; margin: 0 0 4px;">Food stock</h2>
        <p style="font-size: 13.5px; margin: 0 0 10px;" class="text-slate-500">{{ $stock->where('running_low', true)->count() }} running low.</p>
        <div style="{{ $box }}" class="bg-white dark:bg-slate-900 dark:!border-slate-700">
            @forelse($stock as $item)
                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 10px 16px; {{ $loop->first ? '' : 'border-top: 1px solid #f0f1f5;' }}" data-stock-item="{{ $item->id }}" data-low="{{ $item->running_low ? '1' : '0' }}">
                    <div style="flex: 1 1 160px; font-weight: 600;">{{ $item->name }}@if($item->running_low) <span style="font-size: 12px; font-weight: 700; color: #b45309; background: #fef3c7; border-radius: 999px; padding: 2px 8px; margin-left: 6px;">Running low</span>@endif</div>
                    @if($canEdit)
                        <form method="POST" action="{{ route('kitchen.stock.update', $item) }}" style="margin: 0; display: flex; gap: 8px; align-items: center;">
                            @csrf @method('PATCH')
                            <input name="quantity" maxlength="40" value="{{ $item->quantity }}" placeholder="How much" aria-label="{{ $item->name }} quantity" style="{{ $inp }} width: 120px;" class="bg-white dark:bg-slate-800">
                            <button type="submit" style="font-size: 13px; font-weight: 600; text-decoration: underline;">Save</button>
                        </form>
                        <form method="POST" action="{{ route('kitchen.stock.update', $item) }}" style="margin: 0;">
                            @csrf @method('PATCH')
                            <input type="hidden" name="running_low" value="{{ $item->running_low ? 0 : 1 }}">
                            <button type="submit" style="font-size: 13px; font-weight: 600;" class="text-amber-700">{{ $item->running_low ? 'Stocked up' : 'Running low' }}</button>
                        </form>
                        <x-inline-confirm :action="route('kitchen.stock.destroy', $item)" prompt="Take it off the stock list?" data-stock-remove />
                    @else
                        <span class="text-slate-500" style="font-size: 14px;">{{ $item->quantity ?: '—' }}</span>
                    @endif
                </div>
            @empty
                <p style="font-size: 14px; padding: 14px 16px; margin: 0;" class="text-slate-500">Nothing on the stock list yet.{{ $canEdit ? ' Add the first item below.' : '' }}</p>
            @endforelse
        </div>
        @if($canEdit)
            <form method="POST" action="{{ route('kitchen.stock.store') }}" style="{{ $box }} margin-top: 10px; padding: 14px 16px; display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end;" class="bg-white dark:bg-slate-900 dark:!border-slate-700" data-stock-add>
                @csrf
                <label style="flex: 2 1 200px; font-size: 13px; font-weight: 600;">Food
                    <input name="name" required maxlength="80" placeholder="Whole milk" style="{{ $inp }} display: block; width: 100%; margin-top: 4px;" class="bg-white dark:bg-slate-800">
                </label>
                <label style="flex: 1 1 120px; font-size: 13px; font-weight: 600;">How much (optional)
                    <input name="quantity" maxlength="40" placeholder="4 gallons" style="{{ $inp }} display: block; width: 100%; margin-top: 4px;" class="bg-white dark:bg-slate-800">
                </label>
                <button type="submit" style="{{ $btn }}">Add</button>
                <x-input-error :messages="$errors->get('name')" />
            </form>
        @endif
    </section>
</div>
@endsection
