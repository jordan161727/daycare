{{-- Where the Forgot password? email link lands. Standalone like
     change-password: nobody is signed in yet. The address comes from the
     link and cannot be changed here; the rules are on show before Save. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Set a new password · {{ $appName }}</title>
    @include('layouts.favicon')

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-indigo-400 text-slate-800">
<main class="grid min-h-screen place-items-center p-5">
    <section class="w-full max-w-md rounded-3xl bg-white p-8 shadow-2xl sm:p-10">
        <p class="text-sm font-semibold uppercase tracking-widest text-indigo-700">{{ $appName }}</p>
        <h1 class="mt-2 text-3xl font-bold text-slate-900">Set a new password</h1>
        <p class="mt-2 text-slate-500">Your old password stops working once you save this one, and any other device you’re signed in on is signed out.</p>

        <form method="POST" action="{{ route('password.store') }}" class="mt-8 space-y-5" x-data="{ sending: false }" @submit="sending = true" data-reset-form>
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">

            <div>
                <label for="email" class="mb-2 block text-sm font-semibold">Email address</label>
                <input id="email" name="email" type="email" value="{{ $email }}" readonly aria-readonly="true" autocomplete="username"
                       class="w-full cursor-default rounded-xl border-0 bg-slate-50 px-4 py-3 text-slate-600 ring-1 ring-slate-200 focus:outline-none">
                <x-input-error :messages="$errors->get('email')" />
            </div>

            <div x-data="{ show: false }">
                <label for="password" class="mb-2 block text-sm font-semibold">New password</label>
                <div class="relative">
                    <input id="password" name="password" type="password" :type="show ? 'text' : 'password'" required autofocus minlength="12" maxlength="200" autocomplete="new-password" aria-describedby="password-rules"
                           class="w-full rounded-xl border-0 bg-slate-100 py-3 pl-4 pr-20 ring-1 ring-slate-200 focus:ring-2 focus:ring-indigo-500">
                    <button type="button" @click="show = !show" :aria-pressed="show ? 'true' : 'false'" aria-controls="password"
                            class="absolute right-2.5 top-1/2 -translate-y-1/2 rounded-lg bg-white px-3 py-1.5 text-[13px] font-semibold text-slate-600 ring-1 ring-slate-200 transition hover:bg-slate-50"
                            x-text="show ? 'Hide' : 'Show'">Show</button>
                </div>
                <x-input-error :messages="$errors->get('password')" />
            </div>

            <div x-data="{ show: false }">
                <label for="password_confirmation" class="mb-2 block text-sm font-semibold">Confirm new password</label>
                <div class="relative">
                    <input id="password_confirmation" name="password_confirmation" type="password" :type="show ? 'text' : 'password'" required maxlength="200" autocomplete="new-password"
                           class="w-full rounded-xl border-0 bg-slate-100 py-3 pl-4 pr-20 ring-1 ring-slate-200 focus:ring-2 focus:ring-indigo-500">
                    <button type="button" @click="show = !show" :aria-pressed="show ? 'true' : 'false'" aria-controls="password_confirmation"
                            class="absolute right-2.5 top-1/2 -translate-y-1/2 rounded-lg bg-white px-3 py-1.5 text-[13px] font-semibold text-slate-600 ring-1 ring-slate-200 transition hover:bg-slate-50"
                            x-text="show ? 'Hide' : 'Show'">Show</button>
                </div>
            </div>

            <div id="password-rules" class="rounded-xl bg-slate-50 p-4 ring-1 ring-slate-200" data-password-rules>
                <p class="text-sm font-semibold text-slate-700">Your new password needs:</p>
                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-slate-600">
                    @foreach(\App\Support\NewPassword::HINTS as $hint)
                        <li>{{ $hint }}</li>
                    @endforeach
                </ul>
            </div>

            <button :disabled="sending" class="w-full rounded-xl bg-indigo-600 px-4 py-3 font-semibold text-white shadow-lg shadow-indigo-500/25 hover:bg-indigo-700 disabled:cursor-wait disabled:opacity-80">
                <span x-text="sending ? 'Saving…' : 'Save password'">Save password</span>
            </button>
        </form>

        <p class="mt-6 text-center">
            <a href="{{ route('login') }}" class="text-sm font-semibold text-indigo-600 hover:text-indigo-700 hover:underline">Back to sign in</a>
        </p>
    </section>
</main>
</body>
</html>
