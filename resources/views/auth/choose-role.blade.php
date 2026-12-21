<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Choose today's role · {{ $appName }}</title>
    @include('layouts.favicon')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
{{-- "Choose today's role" (Dec 2026, App\Services\StaffRoles): only the roles
     this account may use, last time's ticked. The server checks the choice
     against the account; Director asks for the password again. --}}
<body class="min-h-screen bg-[#f5f7fc] text-slate-800 dark:bg-night-950 dark:text-slate-100">
<main class="mx-auto flex min-h-screen max-w-xl flex-col justify-center px-5 py-10"
      x-data="{ role: @js(old('role', $preselect)) }">
    <div class="mb-6 text-center">
        <p class="text-[11px] font-bold uppercase tracking-[0.22em] text-slate-500">{{ $appName }}</p>
        <h1 class="mt-2 text-3xl font-extrabold">Choose today's role</h1>
        <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">Hi {{ auth()->user()->name }}. What are you working as{{ $current ? '' : ' today' }}?</p>
        @if(session('success'))<p class="mt-3 rounded-xl bg-emerald-50 px-4 py-2 text-sm font-medium text-emerald-800" data-flash>{{ session('success') }}</p>@endif
    </div>

    <form method="POST" action="{{ route('choose-role.store') }}" class="flex flex-col gap-3" data-role-picker>
        @csrf
        @foreach($roles as $role)
            <label class="flex cursor-pointer items-center gap-4 rounded-2xl border-2 bg-white p-5 shadow-sm transition dark:bg-slate-900"
                   :class="role === '{{ $role }}' ? 'border-indigo-600 ring-2 ring-indigo-100 dark:ring-indigo-500/20' : 'border-slate-200 dark:border-slate-700'"
                   data-role-option="{{ $role }}">
                <input type="radio" name="role" value="{{ $role }}" x-model="role" class="h-5 w-5 accent-indigo-600" @checked(old('role', $preselect) === $role)>
                <span class="text-3xl" aria-hidden="true">{{ ['teacher' => '🧑‍🏫', 'chores' => '🧹', 'kitchen' => '🍎', 'director' => '🗂️'][$role] ?? '•' }}</span>
                <span class="min-w-0">
                    <span class="block text-lg font-bold">{{ \App\Services\StaffRoles::label($role) }}@if($current === $role)<span class="ml-2 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-600 dark:bg-slate-800 dark:text-slate-300">now</span>@endif</span>
                    <span class="block text-sm text-slate-500 dark:text-slate-400">{{ \App\Services\StaffRoles::BLURBS[$role] ?? '' }}</span>
                </span>
            </label>
        @endforeach
        @error('role')<p class="text-sm font-medium text-rose-700" role="alert">{{ $message }}</p>@enderror

        @if(in_array('director', $roles, true))
            <label x-show="role === 'director'" x-cloak class="block rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-700 dark:bg-slate-900" data-director-password>
                <span class="mb-1 block text-sm font-semibold">Your password, to work as Director</span>
                <input type="password" name="password" autocomplete="current-password" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
            </label>
        @endif
        @error('password')<p class="text-sm font-medium text-rose-700" role="alert">{{ $message }}</p>@enderror

        <button type="submit" class="mt-2 rounded-2xl bg-indigo-600 px-5 py-4 text-base font-bold text-white hover:bg-indigo-700">Continue</button>
    </form>

    <form method="POST" action="{{ route('logout') }}" class="mt-6 text-center">
        @csrf
        <button type="submit" class="text-sm font-semibold text-slate-500 underline hover:text-slate-700">Not you? Log out</button>
    </form>
</main>
</body>
</html>
