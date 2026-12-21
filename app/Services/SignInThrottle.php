<?php

namespace App\Services;

use App\Models\LoginEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * How many tries the sign-in form and Forgot password allow (QA round 6,
 * B-31: eleven wrong passwords in a row for one address, from one IP, and
 * every one was simply answered).
 *
 * Two counters, both of failures only:
 *
 *   address + IP   config('auth.throttle.attempts') in decay_seconds — the
 *                  person guessing one account's password.
 *   IP alone       config('auth.throttle.ip_attempts') in ip_decay_seconds —
 *                  one machine working through many addresses. Looser,
 *                  because the centre's own staff share an IP.
 *
 * Once either is full, the form stops checking — a right password included —
 * until the window passes. The address is counted whether or not it has an
 * account, so the answer is the same either way and cannot be used to find
 * out who works here. A successful sign-in clears its address + IP counter;
 * the IP counter is left to run out, or signing in to one's own account
 * would wipe a run of guesses at everybody else's.
 *
 * $scope keeps the two forms apart ('login', 'reset'), so asking for a reset
 * link does not use up somebody's sign-in tries or the other way round.
 */
class SignInThrottle
{
    public function __construct(private string $scope = 'login') {}

    public static function for(string $scope): self
    {
        return new self($scope);
    }

    /** Seconds until the form will check again, or null when it will now. */
    public function blockedFor(Request $request, ?string $email): ?int
    {
        [$pair, $ip] = $this->keys($request, $email);
        $c = config('auth.throttle');

        $waits = array_filter([
            RateLimiter::tooManyAttempts($pair, (int) $c['attempts']) ? RateLimiter::availableIn($pair) : null,
            RateLimiter::tooManyAttempts($ip, (int) $c['ip_attempts']) ? RateLimiter::availableIn($ip) : null,
        ], fn ($wait) => $wait !== null);

        return $waits === [] ? null : max(1, max($waits));
    }

    /** One more failure on both counters. */
    public function hit(Request $request, ?string $email): void
    {
        [$pair, $ip] = $this->keys($request, $email);
        $c = config('auth.throttle');

        RateLimiter::hit($pair, (int) $c['decay_seconds']);
        RateLimiter::hit($ip, (int) $c['ip_decay_seconds']);
    }

    /** A sign-in that worked: this address starts again from this IP. */
    public function clear(Request $request, ?string $email): void
    {
        RateLimiter::clear($this->keys($request, $email)[0]);
    }

    /** "Too many sign-in attempts. Try again in 287 seconds." */
    public static function message(int $seconds, string $what = 'sign-in attempts'): string
    {
        return 'Too many '.$what.'. Try again in '.$seconds.' '.($seconds === 1 ? 'second' : 'seconds').'.';
    }

    /** A refusal in Settings > Login history, like the kiosk's. */
    public function record(Request $request, ?string $email): void
    {
        rescue(fn () => LoginEvent::create([
            'user_id' => null,
            'email' => $email !== null ? mb_substr($email, 0, 255) : null,
            'outcome' => LoginEvent::BLOCKED,
            'method' => $this->scope === 'reset' ? 'reset_request' : 'password',
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
        ]), null, false);
    }

    /** @return array{0: string, 1: string} */
    private function keys(Request $request, ?string $email): array
    {
        $address = Str::lower(trim((string) $email));

        return [
            $this->scope.':'.sha1($address).'|'.$request->ip(),
            $this->scope.'-ip:'.$request->ip(),
        ];
    }
}
