<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A question a page asks in the background never uses up what a save
 * flashed for the next page (QA, 15 Dec 2026).
 *
 * Laravel keeps flashed data — a refused save's errors and the answers that
 * were typed — for exactly one more request. On Add child, the duplicate-name
 * check fired as the form was being sent: POST /children (refused, errors
 * flashed), then GET /children/duplicate-check, then GET /children/create.
 * The check was the "one more request", so the form came back empty and
 * without a word of why. Live sync's /live-sync, asked every ten seconds by
 * every open screen, could land in the same gap.
 *
 * A GET that asks for JSON is never the page somebody is shown, so it keeps
 * the flash for the request after it.
 */
class KeepFlashThroughBackgroundRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->isMethod('GET') && $request->expectsJson() && $request->hasSession()) {
            $request->session()->reflash();
        }

        return $response;
    }
}
