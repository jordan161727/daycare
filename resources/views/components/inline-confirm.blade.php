{{-- A Remove that asks in place, not with the browser's confirm() pop-up
     (QA, 17 Dec 2026): the button turns into "Remove? Yes / Cancel" where
     it stands; Escape or Cancel puts it back. With :reason, the question
     carries a required "why" box (the fridge log's food-safety record).

     <x-inline-confirm :action="route('chores.destroy', $chore)" prompt="Take it off the list?" /> --}}
@props([
    'action',
    'method' => 'DELETE',
    'label' => 'Remove',
    'prompt' => 'Remove?',
    'yes' => 'Yes, remove',
    'reason' => false,
    'icon' => false,
])
<form method="POST" action="{{ $action }}" x-data="{ ask: false }" @keydown.escape="ask = false"
      style="margin: 0;" class="inline-flex flex-wrap items-center gap-2" data-inline-confirm {{ $attributes }}>
    @csrf @method($method)
    <button type="button" x-show="!ask" @click="ask = true; $nextTick(() => ($refs.why || $refs.yes).focus())"
            style="font-size: 12.5px; font-weight: 600;" class="text-slate-500 hover:text-rose-600" data-confirm-open @if($icon) aria-label="{{ $label }}" title="{{ $label }}" @endif>@if($icon)<svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4a2 2 0 012-2h4a2 2 0 012 2v2m3 0l-1 14a2 2 0 01-2 2H8a2 2 0 01-2-2L5 6m5 5v6m4-6v6"/></svg>@else{{ $label }}@endif</button>
    <span x-show="ask" x-cloak class="inline-flex flex-wrap items-center gap-2 rounded-xl bg-rose-50 px-2.5 py-1 text-[13px] dark:bg-rose-500/10" role="group" aria-label="{{ $prompt }}" data-confirm-ask>
        <span class="font-semibold text-rose-800 dark:text-rose-200">{{ $prompt }}</span>
        @if($reason)
            <input name="reason" x-ref="why" required maxlength="200" placeholder="Why? (required)" aria-label="Reason"
                   style="border: 1px solid #e7e9f0; border-radius: 8px; padding: 4px 8px; font-size: 13px; width: 180px;" class="bg-white dark:bg-slate-800">
        @endif
        <button type="submit" x-ref="yes" class="font-semibold text-rose-700 underline dark:text-rose-300" data-confirm-yes>{{ $yes }}</button>
        <button type="button" @click="ask = false" class="font-semibold text-slate-600 dark:text-slate-300" data-confirm-cancel>Cancel</button>
    </span>
</form>
