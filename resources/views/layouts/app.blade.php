<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- The centre's today, for every calendar and "today" on the page —
         see resources/js/centre-today.js (QA retest, 18 Nov 2026). --}}
    <meta name="centre-timezone" content="{{ \App\Services\CentreSettings::timezone() }}">
    <meta name="centre-today" content="{{ \App\Services\CentreSettings::today() }}">
    <script>{!! file_get_contents(resource_path('js/centre-today.js')) !!}</script>
    {{-- Every open screen keeps up with the others: see resources/js/live-sync.js. --}}
    <meta name="live-sync-version" content="{{ \App\Services\LiveSync::version() }}" data-url="{{ route('live-sync.version') }}">
    @stack('live-sync')
    {{-- A child just saved: the Add child draft kept on this device is done with (children.partials.draft-script). --}}
    @if(session('child_draft_saved') && auth()->check())<script data-draft-cleared>try { localStorage.removeItem(@js('children.create.draft.'.auth()->id())); } catch (e) {}</script>@endif
    {{-- Its comments stay in the file, not in every page. --}}
    <script>{!! preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', file_get_contents(resource_path('js/live-sync.js'))) !!}</script>

    {{-- Every page: "Its name · AngelNest" (QA, 15 Dec 2026). --}}
    <title>@hasSection('title')@yield('title') · {{ $appName }}@else{{ $appName }}@endif</title>

    @include('layouts.favicon')


    @vite(['resources/css/app.css','resources/js/app.js'])

</head>

<body class="bg-slate-50 text-slate-800 antialiased dark:bg-slate-950 dark:text-slate-100" x-data="appShell" @keydown.escape.window="closeMenu()" @keydown.tab.window="trapMenuFocus($event)" :class="{ 'overflow-hidden': mobileOpen }">
{{-- A form sent back with errors holds answers that were never saved, and a
     reload would ask for the page again without them. Live sync shows its
     bar instead of reloading a page with this on it. --}}
@if($errors->any())<span data-live-sync-busy hidden></span>@endif

<div class="min-h-screen desktop:flex">

    {{-- Sidebar --}}
    @include('layouts.sidebar')


    <div class="min-w-0 flex-1">


        {{-- Navbar --}}
        @include('layouts.navbar')


        {{-- Content --}}
        {{-- Flush to the bar above it. Every page opens with a card that
             carries its own padding, so any gap here was space on top of
             space — and the bar is blurred rather than filled, so content
             sliding under it on scroll needs no runway to do it in. --}}
        <main class="px-4 pb-5 pt-0 sm:px-6 lg:px-8 lg:pb-6">

            {{-- Pages that place the message themselves (Staff, Payroll)
                 say so with @section('own-flash'), or it shows twice. --}}
            @if(session('error') && ! View::hasSection('own-flash'))
                <div class="mb-5 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200">
                    <span class="text-lg" aria-hidden="true">!</span>
                    <p class="font-medium">{{ session('error') }}</p>
                </div>
            @endif

            @yield('content')

        </main>


    </div>


</div>

{{-- Where components put the script they need, once, however many times the
     component itself appears on the page. See the date-range picker. --}}
@stack('scripts')

</body>
</html>
