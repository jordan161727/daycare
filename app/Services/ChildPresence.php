<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Child;
use Illuminate\Support\Collection;

/**
 * Where a child is today: the one rule every screen reads "in" by.
 *
 * QA, Dec 2026: after a child was clocked in and out, Director Attendance
 * still said "1 in" while the dashboard and Teacher Attendance said 0 in,
 * 1 checked out. The register's figure meant "arrived today" (it is what its
 * booked = arrived + absent + still to come adds up from) and is now called
 * that; "here now" on every screen is this.
 *
 *   in         a session signed in and not signed out — on the premises now
 *   returning  signed out, with a later session still booked today
 *              (a School Age child at school, back after three)
 *   out        signed out for the day
 *   expected   booked, not arrived
 *   absent     marked Absent on the register, and not arrived
 *   none       none of those: not booked, not here
 */
final class ChildPresence
{
    public const IN = 'in';

    public const RETURNING = 'returning';

    public const OUT = 'out';

    public const EXPECTED = 'expected';

    public const ABSENT = 'absent';

    public const NONE = 'none';

    /**
     * @param  Collection<int, Attendance>  $rows  the child's sign-ins today
     */
    public static function stateOf(Child $child, Collection $rows, bool $scheduled, bool $markedAbsent): string
    {
        if ($rows->isEmpty() && $markedAbsent) {
            return self::ABSENT;
        }

        if ($rows->contains(fn (Attendance $row) => $row->signed_in_at !== null && $row->signed_out_at === null)) {
            return self::IN;
        }

        if ($rows->isNotEmpty()) {
            // Out, but with a session still to come: at school, back later.
            $done = $rows->pluck('session')->map(fn ($s) => $s ?? 'FULL')->all();
            $later = array_diff($child->sessions(), $done);

            return ($scheduled && $later !== []) ? self::RETURNING : self::OUT;
        }

        return $scheduled ? self::EXPECTED : self::NONE;
    }

    /**
     * Here now, from a day's sign-in and sign-out times by session, as the
     * register holds them: a session with an in and no out.
     *
     * @param  array<string, mixed>  $ins   session => sign-in time
     * @param  array<string, mixed>  $outs  session => sign-out time
     */
    public static function hereFromSessions(array $ins, array $outs): bool
    {
        foreach ($ins as $session => $in) {
            if (filled($in) && blank($outs[$session] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
