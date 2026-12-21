@extends('join.layout')
@section('title', 'Set up your login')
@section('heading', $existing ? 'Add '.$child.' to your app' : 'Set up your login')

@section('content')
    {{-- Only now, with a code that works: the child's first name and room. --}}
    <div class="well" data-join-who>
        <span class="who">Hi {{ $grownUp }}!</span> You’re joining <span class="who">{{ $child }}</span>’s family app{{ $room ? ' · '.$room : '' }}.
    </div>

    <form method="POST" action="{{ route('join.complete') }}" novalidate data-account-form>
        @csrf
        @if($existing)
            <p>You already have a login: <b class="mono">{{ $existing }}</b>. Enter your password to add {{ $child }}.</p>
            <div class="field">
                <label class="label" for="password">Password</label>
                <input class="text" type="password" id="password" name="password" autocomplete="current-password" required @error('password') aria-invalid="true" aria-describedby="password-err" @enderror>
                @error('password')<p class="err" id="password-err" role="alert">{{ $message }}</p>@enderror
            </div>
        @else
            <p>You’ll sign in to the {{ $app }} app with these.</p>
            <div class="field">
                <label class="label" for="username">Username</label>
                <input class="text" id="username" name="username" value="{{ old('username') }}" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" required @error('username') aria-invalid="true" @enderror aria-describedby="username-help">
                @error('username')<p class="err" role="alert">{{ $message }}</p>@else<p class="help" id="username-help">Letters, numbers, dots or underscores.</p>@enderror
            </div>
            <div class="field">
                <label class="label" for="email">Email <span style="text-transform: none; letter-spacing: 0; font-weight: 500;">(optional)</span></label>
                <input class="text" type="email" id="email" name="email" value="{{ old('email') }}" autocomplete="email" @error('email') aria-invalid="true" @enderror>
                @error('email')<p class="err" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label class="label" for="password">Password</label>
                <input class="text" type="password" id="password" name="password" autocomplete="new-password" required @error('password') aria-invalid="true" @enderror aria-describedby="password-help">
                @error('password')<p class="err" role="alert">{{ $message }}</p>@else<p class="help" id="password-help">At least 8 characters, with letters and numbers.</p>@enderror
            </div>
            <div class="field">
                <label class="label" for="password_confirmation">Password again</label>
                <input class="text" type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required>
            </div>
        @endif

        <button type="submit" class="btn" data-join-submit>{{ $existing ? 'Add '.$child : 'Join' }}</button>
    </form>
@endsection
