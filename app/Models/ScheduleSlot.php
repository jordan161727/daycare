<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScheduleSlot extends Model
{
    protected $fillable = ['week_start', 'child_id', 'slot_date', 'session', 'is_scheduled', 'overridden', 'planned_time'];

    protected $casts = [
        'week_start' => 'date:Y-m-d',
        'slot_date' => 'date:Y-m-d',
        'is_scheduled' => 'boolean',
        // Changed by hand on the register for this day: wins over the child's
        // registered days, for this day only (QA, Dec 2026).
        'overridden' => 'boolean',
    ];

    /**
     * The hour this day is booked for, as the browser wants it: "08:00".
     *
     * Stored as a TIME, which comes back with seconds on it. Nothing on the
     * sheet has ever shown a second, and a field pre-filled with "08:00:00"
     * invites somebody to correct it to the value it already held.
     */
    public function plannedTimeValue(): ?string
    {
        return $this->planned_time ? substr((string) $this->planned_time, 0, 5) : null;
    }

    public function child()
    {
        return $this->belongsTo(Child::class);
    }

    /**
     * The days changed by hand on the register, between two dates (QA, 15 Dec
     * 2026). Everything that asks "is this child booked on this day" reads
     * the child's registered days, except where somebody ticked or unticked
     * a day on the register: that day's answer wins. The register's own
     * boxes already work this way; DSS and Reports read this.
     *
     * @param  iterable<int>  $childIds
     * @return array<string, bool> "child_id|Y-m-d" => booked (either session ticked)
     */
    public static function overridesBetween(iterable $childIds, string $from, string $to): array
    {
        $ids = collect($childIds)->values();

        if ($ids->isEmpty() || ! \Illuminate\Support\Facades\Schema::hasColumn('schedule_slots', 'overridden')) {
            return [];
        }

        // A day with any box changed by hand is read whole: an afternoon
        // unticked leaves the morning still booked.
        return static::whereIn('child_id', $ids)
            ->whereDate('slot_date', '>=', $from)->whereDate('slot_date', '<=', $to)
            ->get(['child_id', 'slot_date', 'is_scheduled', 'overridden'])
            ->groupBy(fn (self $slot) => $slot->child_id.'|'.$slot->slot_date->toDateString())
            ->filter(fn ($day) => $day->contains(fn (self $slot) => (bool) $slot->overridden))
            ->map(fn ($day) => $day->contains(fn (self $slot) => (bool) $slot->is_scheduled))
            ->all();
    }
}
