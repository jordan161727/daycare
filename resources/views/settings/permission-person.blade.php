@extends('layouts.app')
@section('title', 'Permissions · '.$person->name)
@section('content')
{{-- Settings › Roles & permissions › one account (Dec 2026). The same form
     as the Access tab on the staff record, reached from Settings so an
     administrator sets everyone's permissions in one place. --}}
@include('children.partials.mock-style')
@include('staff.partials.style')

<div class="mx-auto max-w-5xl lg:flex lg:gap-6">
    @include('settings.tabs')

    <div class="min-w-0 flex-1">
        <a href="{{ route('settings.permissions') }}" class="text-sm font-semibold text-indigo-700 hover:underline dark:text-indigo-300" data-back-to-accounts>← All accounts</a>
        <h1 class="mt-2 text-2xl font-bold tracking-tight">{{ $person->name }}</h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
            {{ $person->jobRoleOrLegacy() ?? 'Job not set' }} · {{ $person->classroom ?: 'No home room' }}
            @if($person->employment === 'INACTIVE') · <span class="font-semibold text-rose-700 dark:text-rose-300">Inactive</span>@endif
        </p>

        {{-- After Save the page comes back at the top: say so there (QA, 19 Dec 2026). --}}
        @if(session('success'))
            <div role="status" class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800 dark:border-emerald-500/40 dark:bg-emerald-500/10 dark:text-emerald-200" data-flash>
                {{ session('success') }}
                @if($accessChanges->isNotEmpty())<a href="#access-changes" class="ml-1 underline">See it in Access changes ↓</a>@endif
            </div>
        @endif

        <div class="ch mt-5">
            <div class="ch-card" data-person-permissions>
                @include('permissions.access-form', ['back' => 'settings', 'cancelUrl' => route('settings.permissions.person', $person)])
            </div>
        </div>
    </div>
</div>
@endsection
