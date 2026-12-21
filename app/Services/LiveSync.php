<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * "Something changed" for every open screen (client, 11 Dec 2026: "all the
 * count — dashboard, teacher, attendance, director attendance — or any data
 * that change, sync all screens").
 *
 * One number that goes up whenever anybody saves anything (see BumpLiveSync).
 * Every open page asks for it every few seconds (resources/js/live-sync.js);
 * when it has moved, the page fetches its data again or redraws itself, when
 * nobody is in the middle of typing.
 *
 * Kept in the cache, which is the file or database store here — shared by
 * every request on the server. If the cache is cleared the number starts
 * again from zero, which every open page reads as "changed" and redraws
 * once: harmless.
 */
class LiveSync
{
    public const KEY = 'live-sync.version';

    public static function version(): int
    {
        return (int) rescue(fn () => Cache::get(self::KEY, 0), 0, false);
    }

    /**
     * The number after this change.
     *
     * Under a lock: the file cache counts up as read-then-write, and two
     * tablets saving in the same instant would otherwise both get N+1 — and
     * a page that made one of those saves would take N+1 as its own and miss
     * the other (tested: 55 duplicates in 200 simultaneous saves without it,
     * none with it). Should the lock not come within three seconds, it
     * counts up anyway: a page that misses one change catches up at the next.
     */
    public static function bump(): int
    {
        $increment = function () {
            Cache::add(self::KEY, 0);

            return Cache::increment(self::KEY);
        };

        return (int) rescue(
            fn () => Cache::lock(self::KEY.'.lock', 5)->block(3, $increment),
            fn () => rescue($increment, 0, false),
            false,
        );
    }
}
