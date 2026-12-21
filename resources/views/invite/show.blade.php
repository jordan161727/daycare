@extends('layouts.public')

@section('title', $state === 'valid' ? 'You’re invited' : ($state === 'used' ? 'Invite already used' : 'Link expired'))

{{-- The page a parent's invite text opens (24 Nov 2026). On a phone, once:
     a centred card, the centre's name on top, and one of three states. --}}
@push('styles')
    main { max-width: 480px; padding: 32px 16px; }
    .card { border: 1px solid #e4eaf0; border-radius: 18px; padding: 28px 22px; text-align: center; box-shadow: 0 6px 24px rgba(18, 41, 75, .06); }
    .centre { font-size: 13px; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; color: #087b88; margin-bottom: 18px; }
    .avatar, .icon { width: 72px; height: 72px; border-radius: 50%; margin: 0 auto 16px; display: flex; align-items: center; justify-content: center; font-size: 26px; font-weight: 800; }
    .avatar { background: #e3edfb; color: #214a7d; }
    .icon { background: #fdf1dc; color: #a35f00; }
    .icon.ok { background: #d8eee8; color: #175c50; }
    .card h1 { font-size: 26px; margin: 0 0 10px; }
    .card p { color: #46576a; font-size: 16px; }
    .buttons { display: grid; gap: 10px; margin: 22px 0; }
    .button { text-align: center; }
    .button.light { background: #eef2f7; color: #12294b; }
    .button.light:hover { background: #e1e8f1; }
    .info { background: #f3f7fc; border-radius: 12px; padding: 14px; font-size: 15px; color: #2c4466; text-align: left; margin: 0 0 18px; }
    .card .small { margin: 0; }
@endpush

@section('content')
    <div class="card" data-invite-state="{{ $state }}">
        <div class="centre">{{ $centre }}</div>

        @if ($state === 'valid')
            <div class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($child->first_name, 0, 1).mb_substr($child->last_name, 0, 1)) }}</div>
            <h1>You’re invited to follow {{ $child->first_name }}</h1>
            <p>{{ $centre }} added you as {{ $child->first_name }}’s {{ $relationship }}. Get the app to see check-ins, daily notes and messages.</p>

            @if ($appStore || $playStore)
                <div class="buttons">
                    @if ($appStore)<a class="button" href="{{ $appStore }}">Download for iPhone</a>@endif
                    @if ($playStore)<a class="button" href="{{ $playStore }}">Download for Android</a>@endif
                </div>
            @endif

            <p class="info">In the app, sign in with <b>(•••) •••-{{ $phoneEnd }}</b> — the number this invite was sent to. We’ll text you a code.</p>
            <p class="small">This link expires {{ $expiresAt->format('M j, g:i A') }}.</p>
        @elseif ($state === 'used')
            <div class="icon ok" aria-hidden="true">✓</div>
            <h1>This invite was already used</h1>
            <p>If that was you, open the app and sign in with your phone number. If it wasn’t, contact the centre.</p>
            <div class="buttons">
                @if ($appStore || $playStore)<a class="button" href="{{ $appStore ?: $playStore }}">Open the app</a>@endif
                @if ($centrePhone)<a class="button light" href="tel:{{ preg_replace('/[^\d+]/', '', $centrePhone) }}">Call the centre</a>@endif
            </div>
        @else
            <div class="icon" aria-hidden="true">⏱</div>
            <h1>This link has expired</h1>
            <p>Invite links work for 48 hours. Ask {{ $centre }} to resend your invite — you’ll get a new text.</p>
            @if ($centrePhone)
                <div class="buttons"><a class="button" href="tel:{{ preg_replace('/[^\d+]/', '', $centrePhone) }}">Call the centre</a></div>
            @endif
        @endif
    </div>
@endsection
