{{--
    The 6 PM "Children not checked out" email — "Brand header with count"
    (Jordan's mock-up, 15 Dec 2026).

    Expects:
      $date      – Carbon: the day the children were checked in
      $children  – each: name, grade, checked_in_at (Carbon), and optionally
                   url (the register opened on that child)
      $url       – the attendance sheet for that day
      $asOf      – Carbon: when the list was taken (defaults to now)
      $centre    – the centre's name (defaults to the Settings name)
      $settingsUrl – where the office changes this (optional)

    Tables and inline styles only: Gmail, Outlook and most other mail clients
    drop <style> blocks and ignore classes.
--}}
@php
    $count = count($children);
    $tz = config('app.timezone');
    $asOf = ($asOf ?? now())->copy()->timezone($tz);
    $centre = $centre ?? \App\Models\Setting::get('company.name', config('daycare.company.name'));
    $font = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
    $initials = function (string $name): string {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = mb_substr($parts[0] ?? '', 0, 1);
        // The first two names, as the mock-up has it: Naomi Merced Ayala is NM.
        $last = mb_substr($parts[1] ?? '', 0, 1);

        return mb_strtoupper($first.$last);
    };
    $since = function ($at) use ($asOf, $tz): string {
        $minutes = max(0, (int) $at->copy()->timezone($tz)->diffInMinutes($asOf, false));

        return intdiv($minutes, 60).'h '.($minutes % 60).'m';
    };
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light only">
    <title>Children not checked out</title>
</head>
<body style="margin:0; padding:0; background-color:#f4f5fa; -webkit-font-smoothing:antialiased;">

    {{-- Inbox preview text --}}
    <div style="display:none; max-height:0; overflow:hidden; mso-hide:all;">
        {{ $count }} {{ \Illuminate\Support\Str::plural('child', $count) }} checked in on {{ $date->format('D, M j') }} {{ $count === 1 ? 'has' : 'have' }} not been checked out.
    </div>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f5fa;">
        <tr>
            <td align="center" style="padding:32px 16px;">

                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px; font-family:{{ $font }};">

                    {{-- The card --}}
                    <tr>
                        <td style="background-color:#ffffff; border-radius:14px; overflow:hidden; box-shadow:0 1px 3px rgba(28,33,48,0.08);">

                            {{-- Brand header with count --}}
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#b8c2ea; border-radius:14px 14px 0 0;" data-email-header>
                                <tr>
                                    <td style="padding:24px 22px 22px 22px; vertical-align:middle;">
                                        <div style="font-size:10px; line-height:14px; font-weight:700; letter-spacing:0.06em; text-transform:uppercase; color:#1c2557;">{{ $centre }}</div>
                                        <div style="margin-top:4px; font-size:21px; line-height:27px; font-weight:700; color:#10163d;">Children not checked out</div>
                                        <div style="margin-top:3px; font-size:13px; line-height:18px; color:#2f3a75;">{{ $date->format('D, M j') }} · as of {{ $asOf->format('g:i A') }}</div>
                                    </td>
                                    <td width="76" align="right" style="padding:18px 22px 18px 0; vertical-align:middle;">
                                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="64" height="64" style="width:64px; height:64px; background-color:#ffffff; border-radius:32px;">
                                            <tr>
                                                <td align="center" valign="middle" style="font-family:{{ $font }};">
                                                    <div style="font-size:24px; line-height:24px; font-weight:800; color:#10163d;" data-email-count>{{ $count }}</div>
                                                    <div style="margin-top:3px; font-size:7px; line-height:8px; font-weight:700; letter-spacing:0.06em; color:#b4412c;">{{ strtoupper(\Illuminate\Support\Str::plural('child', $count)) }}</div>
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                {{-- What it is about --}}
                                <tr>
                                    <td style="padding:18px 22px 8px 22px; font-size:12.5px; line-height:19px; color:#7a4a3a;">
                                        These children were checked in but have no check-out yet. If they’ve gone home, check them out so the day’s attendance is complete.
                                    </td>
                                </tr>

                                {{-- One row a child --}}
                                @foreach($children as $child)
                                    @php($child = (array) $child)
                                    <tr>
                                        <td style="padding:0 22px;">
                                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-bottom:{{ $loop->last ? '0' : '1px solid #eef0f5' }};" data-email-child>
                                                <tr>
                                                    <td width="40" style="padding:12px 0; vertical-align:middle;">
                                                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="30" height="30" style="width:30px; height:30px; background-color:#e9ecf8; border-radius:15px;">
                                                            <tr><td align="center" valign="middle" style="font-family:{{ $font }}; font-size:10px; font-weight:700; color:#4a56a6;">{{ $initials($child['name']) }}</td></tr>
                                                        </table>
                                                    </td>
                                                    <td style="padding:12px 8px 12px 0; vertical-align:middle;">
                                                        <div style="font-size:13.5px; line-height:18px; font-weight:700; color:#1c2130;">{{ $child['name'] }}</div>
                                                        <div style="margin-top:1px; font-size:11.5px; line-height:16px; color:#6b7280;">{{ $child['grade'] }} · in at {{ $child['checked_in_at']->copy()->timezone($tz)->format('g:i A') }} · <span style="color:#3f6fd1;">{{ $since($child['checked_in_at']) }}</span></div>
                                                    </td>
                                                    <td align="right" style="padding:12px 0; vertical-align:middle; white-space:nowrap;">
                                                        <a href="{{ $child['url'] ?? $url }}" target="_blank" style="display:inline-block; padding:6px 13px; font-size:11.5px; line-height:16px; font-weight:600; color:#1c2130; text-decoration:none; border:1px solid #d5d9e4; border-radius:999px; background-color:#ffffff;">Check out</a>
                                                    </td>
                                                </tr>
                                            </table>
                                        </td>
                                    </tr>
                                @endforeach

                                {{-- Still on site? --}}
                                <tr>
                                    <td style="padding:14px 22px 22px 22px;">
                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f2f3f8; border-radius:10px;">
                                            <tr>
                                                <td style="padding:16px; font-size:11.5px; line-height:16px; color:#6b7280;">Still on site? No action needed.</td>
                                                <td align="right" style="padding:12px 14px; white-space:nowrap;">
                                                    <a href="{{ $url }}" target="_blank" style="display:inline-block; padding:10px 18px; font-size:12.5px; line-height:16px; font-weight:700; color:#ffffff; text-decoration:none; border-radius:999px; background-color:#1e5f99;">Open attendance sheet</a>
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Footer --}}
                    <tr>
                        <td align="center" style="padding:16px 8px 0 8px; font-size:11px; line-height:17px; color:#6b7280;">
                            Sent automatically to {{ $centre }} administrators.<br>
                            @if(! empty($settingsUrl))
                                <a href="{{ $settingsUrl }}" target="_blank" style="color:#6b7280; text-decoration:underline;">Notification settings</a>
                            @endif
                        </td>
                    </tr>
                </table>

            </td>
        </tr>
    </table>
</body>
</html>
