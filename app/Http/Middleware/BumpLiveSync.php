<?php

namespace App\Http\Middleware;

use App\Services\LiveSync;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every save tells the open screens (see App\Services\LiveSync).
 *
 * Any request that writes — POST, PUT, PATCH, DELETE — and succeeded moves
 * the number on: a check-in on a tablet, a cell on Director Attendance, a
 * kiosk punch, a parent's absence from the app. Rather than a list of the
 * screens that count, a list of the writes that change nothing anybody else
 * is looking at: signing in and out, your own password and profile, PIN
 * attempts, Messages (which has its own unread check).
 *
 * The new number goes back on the response (X-Live-Sync), so the page that
 * made the change knows it already has it and does not redraw for its own
 * save.
 */
class BumpLiveSync
{
    /** Writes that change nothing on anybody else's screen. */
    private const QUIET = [
        'login', 'login.*', 'logout', 'password.*', 'profile.*',
        'messages.*', 'sms.*',
        'kiosk.unlock', 'kiosk.lock', '*.identify', 'room.kiosk.setup*',
        'api.parent.login.*', 'api.parent.logout', 'api.parent.read', 'api.parent.devices.*', 'api.parent.join.*',
        'api.parent.send', 'api.parent.upload', 'api.parent.open',
        'live-sync.*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)
            || $response->getStatusCode() >= 400) {
            return $response;
        }

        $name = (string) $request->route()?->getName();

        if ($name !== '' && Str::is(self::QUIET, $name)) {
            return $response;
        }

        $response->headers->set('X-Live-Sync', (string) LiveSync::bump());

        return $response;
    }
}
