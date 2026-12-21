<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $app }} flyer · {{ $centre }}</title>
    {{-- The front desk's handout (25 Nov 2026, Family app page): one page,
         prints on Letter, says how a family gets on the app. Nothing on it
         is about any one family. --}}
    <style>
        :root { --ink: #1c2130; --muted: #5f6676; --line: #e7e9f0; --brand: #b4c0e8; --soft: #eef1fb; --accent: #1b5e91; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f6f7fb; color: var(--ink); font-family: Inter, system-ui, sans-serif; font-size: 16px; line-height: 24px; }
        .sheet { max-width: 720px; margin: 24px auto; background: #fff; border: 1px solid var(--line); border-radius: 20px; padding: 48px; }
        .top { background: var(--brand); margin: -48px -48px 32px; padding: 32px 48px; border-radius: 20px 20px 0 0; }
        .top p { margin: 0; font-size: 13px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; }
        h1 { margin: 6px 0 0; font-size: 34px; line-height: 40px; }
        .lede { font-size: 18px; line-height: 28px; color: var(--muted); margin: 0 0 28px; }
        ol { list-style: none; padding: 0; margin: 0 0 28px; display: grid; gap: 16px; }
        li { display: flex; gap: 16px; align-items: flex-start; padding: 16px; border-radius: 12px; background: var(--soft); }
        li b.n { flex: none; width: 36px; height: 36px; border-radius: 999px; background: var(--accent); color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 16px; }
        li strong { display: block; font-size: 17px; }
        .gets { display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px 24px; margin: 0 0 28px; padding: 0; list-style: none; }
        .gets li { background: none; padding: 0; gap: 8px; align-items: center; }
        .gets li::before { content: "✓"; color: #15803d; font-weight: 700; }
        .scan { display: grid; grid-template-columns: repeat(2, 1fr); gap: 16px; margin: 0 0 28px; }
        .store { border: 2px solid var(--line); border-radius: 16px; padding: 20px; text-align: center; display: flex; flex-direction: column; align-items: center; gap: 8px; }
        .store img { width: 180px; height: 180px; display: block; }
        .store h3 { margin: 0; font-size: 20px; line-height: 28px; }
        .store p { margin: 0; font-size: 14px; color: var(--muted); }
        .store .url { font-size: 12px; word-break: break-all; }
        .store.missing { border-style: dashed; justify-content: center; min-height: 260px; }
        .store.missing code { font-size: 12px; background: var(--soft); padding: 2px 6px; border-radius: 6px; }
        .foot { border-top: 1px solid var(--line); padding-top: 20px; font-size: 14px; color: var(--muted); }
        .print { display: flex; justify-content: center; margin: 0 0 24px; }
        .print button { font: inherit; font-weight: 600; min-height: 44px; padding: 0 24px; border-radius: 999px; border: 0; background: var(--accent); color: #fff; cursor: pointer; }
        @media print {
            /* One Letter page: tighter spacing, smaller codes (still 1.5in+, easy to scan). */
            @page { size: letter; margin: 0.4in; }
            body { background: #fff; font-size: 14px; line-height: 20px; }
            h1 { font-size: 28px; line-height: 34px; }
            .lede { font-size: 16px; line-height: 24px; margin-bottom: 16px; }
            .gets { margin-bottom: 16px; }
            .scan { margin-bottom: 16px; gap: 12px; }
            .store { padding: 12px; gap: 4px; }
            .store img { width: 160px; height: 160px; }
            ol { gap: 8px; margin-bottom: 16px; }
            li { padding: 10px 12px; }
            .top { padding: 20px 24px !important; }
            .sheet { margin: 0; border: 0; max-width: none; padding: 0 12px; }
            .top { margin: 0 -12px 28px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            li, li b.n { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .print, .no-print { display: none !important; }
            .store, .store img { break-inside: avoid; }
        }
        @media (max-width: 600px) { .sheet { margin: 0; border-radius: 0; padding: 24px 16px; } .top { margin: -24px -16px 24px; padding: 24px 16px; border-radius: 0; } .gets, .scan { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
    <div class="print"><button type="button" onclick="window.print()">Print this flyer</button></div>
    <main class="sheet">
        <div class="top">
            <p>{{ $centre }}</p>
            <h1>Follow your child’s day on {{ $app }}</h1>
        </div>
        <p class="lede">One grown-up for each child gets the {{ $app }} app. It’s free, and it’s how we share your child’s day with you.</p>

        <ul class="gets">
            <li>Check-in and pick-up times</li>
            <li>Daily reports and photos</li>
            <li>Messages from the classroom</li>
            <li>Telling us about an absence</li>
        </ul>

        {{-- Scan with the phone's camera: one code for each store. --}}
        <div class="scan" data-scan>
            @foreach($stores as [$phone, $store, $env, $url, $qr])
                @if($qr)
                    <div class="store" data-store="{{ $phone }}">
                        <img src="{{ $qr }}" alt="QR code: get {{ $app }} on {{ $store }}">
                        <h3>{{ $phone }}</h3>
                        <p>Scan with your camera to get {{ $app }} from {{ $store === 'App Store' ? 'the App Store' : $store }}</p>
                    </div>
                @else
                    {{-- Staff only: hidden when printed. --}}
                    <div class="store missing no-print" data-store-missing="{{ $phone }}">
                        <h3>{{ $phone }}</h3>
                        <p>The {{ $phone }} code shows here once the {{ $store }} link is set (<code>{{ $env }}</code>). It won’t print until then.</p>
                    </div>
                @endif
            @endforeach
        </div>

        <ol>
            <li><b class="n">1</b><div><strong>Scan and get the app</strong>Use the code for your phone above. You’ll also get a text from us{{ $office ? ' at '.$office : '' }} with your own invite link.</div></li>
            <li><b class="n">2</b><div><strong>Sign in with your cell number</strong>Use the number we have on file for you. We’ll text you a 6-digit code.</div></li>
            <li><b class="n">3</b><div><strong>One grown-up for each child</strong>If the app says it doesn’t know your number, ask us. We may have another grown-up down for your child, or an old number.</div></li>
        </ol>

        <p class="foot">No text yet, or a new cell number? Ask us at drop-off or pick-up and we’ll send a fresh invite. No cell phone? Ask for an invite code instead.</p>
    </main>
    @if($slips !== [])
        {{-- "Include codes on flyer": the code slips, from the next page. --}}
        <div style="break-before: page;" data-flyer-codes>
            @include('parent-app._codes-sheet')
        </div>
    @endif
</body>
</html>
