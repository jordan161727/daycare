<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A new password signs out every other session (forgot-password round).
 *
 * Each signed-in session keeps a fingerprint of the password it was opened
 * with — an HMAC under APP_KEY, never the hash itself. When the account's
 * password changes (a reset link, Profile, or a director's Save password),
 * every other session's fingerprint stops matching and the next page it asks
 * for signs it out. The request that made the change re-stamps its own
 * session on the way out, so the person who changed it stays in.
 *
 * Works with any session driver; User::endSessions() covers database
 * sessions only, and local .env keeps them in files. Like Laravel's own
 * AuthenticateSession, but keyed to the user too, so a session that changes
 * hands is never mistaken for a changed password.
 */
class EndSessionsAfterPasswordChange
{
    public const KEY = 'password_fingerprint';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $guard = Auth::guard('web');
        $user = $guard->user();

        if ($user !== null) {
            $stamp = $request->session()->get(self::KEY);

            if (is_array($stamp)
                && ($stamp['id'] ?? null) === $user->getAuthIdentifier()
                && ! hash_equals((string) ($stamp['hash'] ?? ''), $this->fingerprint($user->getAuthPassword()))) {
                $guard->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                throw new AuthenticationException('Your password was changed. Sign in again.', ['web']);
            }
        }

        $response = $next($request);

        if ($request->hasSession() && ($user = $guard->user()) !== null) {
            $request->session()->put(self::KEY, [
                'id' => $user->getAuthIdentifier(),
                'hash' => $this->fingerprint($user->getAuthPassword()),
            ]);
        }

        return $response;
    }

    private function fingerprint(?string $passwordHash): string
    {
        return hash_hmac('sha256', (string) $passwordHash, (string) config('app.key'));
    }
}
