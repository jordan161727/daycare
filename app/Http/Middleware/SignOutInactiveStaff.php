<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A staff account set to Inactive is signed out on its next page (QA,
 * 22 Dec 2026). Saving Inactive also deletes the account's database
 * sessions (User::endSessions), but local .env keeps sessions in files, and
 * a "remember me" cookie would sign them straight back in — this catches
 * every one of those on the next click, whatever the session driver.
 */
class SignOutInactiveStaff
{
    public const MESSAGE = 'This account is inactive, so it can’t sign in. Ask the director to make it active again.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->hasSession() ? Auth::guard('web')->user() : null;

        if ($user instanceof User && $user->isInactiveStaff()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                return response()->json(['message' => self::MESSAGE], 401);
            }

            return redirect()->route('login')->withErrors(['email' => self::MESSAGE]);
        }

        return $next($request);
    }
}
