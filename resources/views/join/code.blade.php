@extends('join.layout')
@section('title', 'Join')
@section('heading', 'Join your child’s family app')

@php
    $errors_ = [
        'expired' => ['This code has expired', 'Codes work for '.config('daycare.parent_app.invitation_expiry_days', 14).' days. Ask the front desk for a new one — it takes a minute.'],
        'cancelled' => ['This code no longer works', 'The front desk made a new code or stopped this one. Ask them for the latest.'],
        'used' => ['This code has already been used', 'If that was you, open the '.$app.' app and sign in with your username. If it wasn’t, tell the front desk.'],
        'locked' => ['This code is locked', 'Too many wrong tries. Ask the front desk for a new code.'],
        'not_found' => ['We couldn’t find that code', 'Check the letters and numbers on your slip and try again.'],
        'throttled' => ['Too many tries', 'Wait a minute, then try again.'],
    ];
    $problem = $error ? ($errors_[$error] ?? $errors_['not_found']) : null;
@endphp

@section('content')
    <p>Enter the code from the front desk. You’ll set up your login next.</p>

    <form method="POST" action="{{ route('join.check') }}" novalidate data-join-form>
        @csrf
        @if($token)<input type="hidden" name="token" value="{{ $token }}">@endif

        @if($problem)
            <div class="alert" role="alert" data-join-error="{{ $error }}"><b>{{ $problem[0] }}</b><span>{{ $problem[1] }}</span></div>
        @endif

        <div class="field">
            <label class="label" for="code">Invite code</label>
            <input class="code" id="code" name="code" value="{{ $code }}" placeholder="XXXX-XXXX" maxlength="12"
                autocomplete="one-time-code" autocapitalize="characters" autocorrect="off" spellcheck="false" inputmode="text"
                aria-describedby="code-help" @if($problem) aria-invalid="true" @endif data-code-input>
            <p class="help" id="code-help" aria-live="polite" data-code-help>8 letters and numbers, like K7QM-3XPA. Capitals and the dash don’t matter.</p>
        </div>

        <button type="submit" class="btn" data-continue>Continue</button>
    </form>

    <div class="notes">
        <p>Got a link instead? Tap it and the code fills in for you.</p>
        <p>No code? Ask the front desk — they can make one in a minute.</p>
    </div>
@endsection

@push('scripts')
<script>
    (function () {
        // Capitals, no ambiguous characters (0 O 1 I L), the dash after four.
        var ok = @js(\App\Models\ParentInvite::CODE_ALPHABET);
        var input = document.querySelector('[data-code-input]');
        var help = document.querySelector('[data-code-help]');
        var button = document.querySelector('[data-continue]');
        var first = help.textContent;
        function tidy() {
            var raw = input.value.toUpperCase().split('').filter(function (c) { return ok.indexOf(c) !== -1; }).join('').slice(0, 8);
            input.value = raw.length > 4 ? raw.slice(0, 4) + '-' + raw.slice(4) : raw;
            var done = raw.length === 8;
            // A code just refused doesn't "look good" until it's changed.
            var good = done && input.getAttribute('aria-invalid') !== 'true';
            button.disabled = ! done;
            help.textContent = good ? 'Looks good — tap Continue.' : first;
            help.classList.toggle('ok', good);
        }
        input.addEventListener('input', function () { input.removeAttribute('aria-invalid'); tidy(); });
        tidy();
        if (! input.value) input.focus();
    })();
</script>
@endpush
