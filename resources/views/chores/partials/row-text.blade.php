{{-- One chore's words: its name, where, and who ticked it when. --}}
<span class="block text-sm font-semibold {{ $check ? 'text-slate-400 line-through dark:text-slate-500' : '' }}">{{ $chore->name }}</span>
<span class="mt-1 flex flex-wrap items-center gap-2 text-xs">
    @if(filled($chore->area))<span class="rounded-md px-1.5 py-0.5 text-[11px] font-semibold ring-1 {{ $tone($chore->area) }}">{{ $chore->area }}</span>@endif
    @if($check)<span class="text-slate-500">Done by {{ $check->user?->name ?? 'a former staff member' }} · {{ $check->done_at->format('g:i A') }}</span>@endif
</span>
