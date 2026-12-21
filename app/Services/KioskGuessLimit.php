<?php

namespace App\Services;

use App\Models\StaffDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Wrong cards and PINs at the staff clock and the room tablets.
 *
 * The screens need no login, so before this anybody standing at one could
 * key PIN after PIN: each was checked and logged, nothing slowed them down.
 * Now a kiosk that has had config('kiosk.guess_max_attempts') wrong cards or
 * PINs within config('kiosk.guess_decay_minutes') minutes stops checking for
 * that many minutes and answers "Too many tries — ask the office".
 *
 * Two counters, both of failures only:
 *
 *   - this device at this address: one fumbling person blocks one screen;
 *   - this address as a whole, at four times that: /clock pairs any browser
 *     that opens it as a new device, so a script that throws its cookies away
 *     would otherwise get a fresh device, and five more tries, every time.
 *     Every tablet in a centre leaves by one address, which is why that
 *     counter is looser.
 *
 * A right PIN or card never clears either counter. Otherwise one person
 * clocking in correctly would wipe out the block somebody else was guessing
 * their way into. The counters simply run out after their minutes.
 *
 * While blocked, the secret is not looked up at all, so a blocked screen
 * cannot be used to learn whether a PIN is right.
 */
class KioskGuessLimit
{
    public function maxAttempts(): int
    {
        return max(1, (int) config('kiosk.guess_max_attempts', 5));
    }

    public function minutes(): int
    {
        return max(1, (int) config('kiosk.guess_decay_minutes', 5));
    }

    public function blocked(Request $request, StaffDevice $device): bool
    {
        foreach (array_keys($this->counters($request, $device)) as $key) {
            if (Cache::has($this->blockKey($key))) {
                return true;
            }
        }

        return false;
    }

    /** A wrong card or PIN: counted, and the block started once it is the last allowed. */
    public function fail(Request $request, StaffDevice $device): void
    {
        $seconds = $this->minutes() * 60;

        foreach ($this->counters($request, $device) as $key => $max) {
            if (RateLimiter::hit($key, $seconds) >= $max) {
                Cache::add($this->blockKey($key), true, $seconds);
                // Starts again from nothing when the block runs out.
                RateLimiter::clear($key);
            }
        }
    }

    /** What a blocked screen is told. The screens word "blocked" as "Too many tries — ask the office." */
    public function response(): JsonResponse
    {
        return response()->json(['status' => 'blocked', 'minutes' => $this->minutes()], 429);
    }

    /** @return array<string, int> counter key => failures allowed */
    private function counters(Request $request, StaffDevice $device): array
    {
        $ip = (string) $request->ip();

        return [
            'kiosk-guess:'.$ip.'|'.$device->kind.':'.$device->id => $this->maxAttempts(),
            'kiosk-guess:'.$ip => $this->maxAttempts() * 4,
        ];
    }

    private function blockKey(string $key): string
    {
        return $key.':blocked';
    }
}
