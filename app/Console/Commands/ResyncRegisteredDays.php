<?php

namespace App\Console\Commands;

use App\Models\Child;
use App\Services\WeekSchedule;
use Illuminate\Console\Command;

/**
 * Bring every open week into line with the days on each child's record.
 *
 * Weeks used to be built by copying the week before forward, so a child whose
 * record says Mon/Wed/Fri could still be booked every weekday if an earlier
 * week had them that way (QA, Dec 2026: Ava Cruz, expected Tue and Thu).
 * New weeks are now built from the record; this puts the weeks already open
 * right. Run once after deploying, and nightly after that.
 *
 * Never touches a finished week, a day the child attended, or a day changed
 * by hand on the register (WeekSchedule::resyncRegisteredDays). A hand change
 * made before the register started marking them cannot be told from a copied
 * tick, so --dry-run first says how many days would move.
 */
class ResyncRegisteredDays extends Command
{
    protected $signature = 'schedule:resync-registered-days {--dry-run : Count what would change, change nothing}';

    protected $description = 'Re-tick open weeks from the days on each child\'s record';

    public function handle(WeekSchedule $weeks): int
    {
        $children = Child::where('status', 'Active')->get()
            ->filter(fn (Child $child) => $child->scheduleDays() !== null);

        $moved = 0;
        $touched = 0;

        if ($this->option('dry-run')) {
            \Illuminate\Support\Facades\DB::beginTransaction();
        }

        foreach ($children as $child) {
            $n = $weeks->resyncRegisteredDays($child);
            $moved += $n;
            $touched += $n > 0 ? 1 : 0;
        }

        if ($this->option('dry-run')) {
            \Illuminate\Support\Facades\DB::rollBack();
            $this->info("Would move {$moved} booked day(s) for {$touched} child(ren). Nothing changed.");

            return self::SUCCESS;
        }

        $this->info("Moved {$moved} booked day(s) for {$touched} child(ren).");

        return self::SUCCESS;
    }
}
