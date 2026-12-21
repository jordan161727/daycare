{{-- A Forgot password? link that no longer works: past its time, used
     already, replaced by a newer one, or not ours. One answer for all of
     them, and the way to get a link that works. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Link expired · {{ $appName }}</title>
    @include('layouts.favicon')

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-indigo-400 text-slate-800">
<main class="grid min-h-screen place-items-center p-5">
    <section class="w-full max-w-md rounded-3xl bg-white p-8 shadow-2xl sm:p-10" data-reset-link-expired>
        <p class="text-sm font-semibold uppercase tracking-widest text-indigo-700">{{ $appName }}</p>
        <h1 class="mt-2 text-3xl font-bold text-slate-900">This link has expired or was already used</h1>
        <p class="mt-3 text-slate-500">
            Each reset link works once, for {{ \App\Http\Controllers\ForgotPasswordController::minutes() }} minutes, and asking for a new one switches off the older ones.
        </p>

        <a href="{{ route('password.request') }}"
           class="mt-8 block w-full rounded-xl bg-indigo-600 px-4 py-3 text-center font-semibold text-white shadow-lg shadow-indigo-500/25 hover:bg-indigo-700">
            Email me a new link
        </a>

        <p class="mt-6 text-center">
            <a href="{{ route('login') }}" class="text-sm font-semibold text-indigo-600 hover:text-indigo-700 hover:underline">Back to sign in</a>
        </p>
    </section>
</main>
</body>
</html>
