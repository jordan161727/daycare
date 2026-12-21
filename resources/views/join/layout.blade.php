<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · {{ $app }}</title>
    @includeIf('layouts.favicon')
    {{-- /join (25 Nov 2026): a parent with an invite code, on a phone, once.
         Plain CSS and a few lines of script — not the staff app's bundle. --}}
    <style>
        :root { --ink: #1d2140; --muted: #555b74; --line: #e4e6f0; --control: #d5d8e6; --peri: #5a63c9; --bg: #eef0fb; --well: #f5f6fb;
            --accent: #2563eb; --accent-ink: #1d4ed8; --accent-soft: #e6eeff; --ok: #146c3e; --ok-soft: #e3f4ea; --bad: #a3241a; --bad-soft: #fde7e5; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--ink); font: 16px/24px Inter, system-ui, -apple-system, sans-serif; }
        .top { background: var(--peri); color: #fff; padding: 20px 20px 64px; }
        .top .brand { margin: 0; font-size: 13px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; opacity: .92; }
        .top h1 { margin: 10px 0 0; font-size: 28px; line-height: 34px; font-weight: 700; }
        .wrap { max-width: 480px; margin: 0 auto; }
        .card { background: #fff; border-radius: 20px; margin: -40px 16px 24px; padding: 24px 20px; box-shadow: 0 1px 2px rgb(29 33 64 / .05), 0 12px 32px -20px rgb(29 33 64 / .25); }
        .card > p { margin: 0 0 16px; color: var(--muted); }
        .label { display: block; margin: 0 0 6px; font-size: 12px; line-height: 16px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); }
        .field { margin: 0 0 16px; }
        input.text { width: 100%; height: 48px; padding: 0 14px; border: 1.5px solid var(--control); border-radius: 12px; font: inherit; color: var(--ink); background: #fff; }
        input.code { width: 100%; height: 64px; border: 1.5px solid var(--control); border-radius: 14px; text-align: center; font: 700 30px/1 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; letter-spacing: .12em; color: var(--ink); text-transform: uppercase; }
        input:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
        input[aria-invalid="true"] { border-color: var(--bad); }
        .help { margin: 6px 0 0; font-size: 14px; line-height: 20px; color: var(--muted); }
        .help.ok { color: var(--ok); font-weight: 600; }
        .err { margin: 6px 0 0; font-size: 14px; line-height: 20px; color: var(--bad); font-weight: 600; }
        .alert { margin: 0 0 16px; padding: 12px 14px; border-radius: 12px; background: var(--bad-soft); color: var(--bad); }
        .alert b { display: block; }
        .alert span { color: var(--ink); font-size: 14px; line-height: 20px; }
        .btn { display: flex; align-items: center; justify-content: center; width: 100%; min-height: 52px; border: 0; border-radius: 999px; background: var(--accent); color: #fff; font: 600 16px/1 Inter, system-ui, sans-serif; cursor: pointer; text-decoration: none; }
        .btn:disabled { background: var(--control); color: var(--muted); cursor: default; }
        .btn.light { background: var(--accent-soft); color: var(--accent-ink); }
        .btns { display: grid; gap: 10px; margin: 16px 0 0; }
        .notes { margin: 18px 0 0; padding: 16px 0 0; border-top: 1px solid var(--line); font-size: 14px; line-height: 20px; color: var(--muted); }
        .notes p { margin: 0 0 8px; }
        .well { background: var(--well); border-radius: 14px; padding: 14px 16px; margin: 0 0 16px; }
        .who { font-weight: 600; color: var(--ink); }
        .mono { font-family: 'JetBrains Mono', ui-monospace, monospace; }
        a { color: var(--accent-ink); }
        :focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
    </style>
</head>
<body>
    <div class="wrap">
        <header class="top">
            <p class="brand">{{ $app }}</p>
            <h1>@yield('heading')</h1>
        </header>
        <main class="card">
            @yield('content')
        </main>
    </div>
    @stack('scripts')
</body>
</html>
