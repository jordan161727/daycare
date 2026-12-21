<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Invite codes · {{ config('daycare.parent_app.name') }}</title>
    {{-- Invite code slips to print (25 Nov 2026): one slip, or the codes
         picked on the Family app page. Codes that no longer work aren't printed. --}}
    <style>
        @page { margin: 10mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #eef0fb; font-family: Inter, system-ui, sans-serif; }
        .bar { max-width: 188mm; margin: 24px auto 12px; display: flex; justify-content: space-between; align-items: center; gap: 12px; color: #1d2140; font-size: 14px; }
        .bar button { font: inherit; font-weight: 600; min-height: 44px; padding: 0 20px; border-radius: 999px; border: 0; background: #2563eb; color: #fff; cursor: pointer; }
        .none { max-width: 480px; margin: 64px auto; background: #fff; border-radius: 20px; padding: 32px; text-align: center; color: #555b74; }
        @media screen { .slips-page { padding: 10mm; box-sizing: content-box; border-radius: 12px; box-shadow: 0 8px 24px -18px rgb(29 33 64 / .3); } }
        @media print { body { background: #fff; } .bar { display: none; } }
    </style>
</head>
<body>
    @if($slips === [])
        <p class="none" data-no-slips>No working codes to print. Make a code on the Family app page first — a stopped, used or expired code isn’t printed.</p>
    @else
        <div class="bar"><span>{{ count($slips) }} {{ count($slips) === 1 ? 'slip' : 'slips' }}</span><button type="button" onclick="window.print()">Print</button></div>
        @include('parent-app._codes-sheet')
    @endif
</body>
</html>
