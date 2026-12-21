<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One job on the day's chores list ("Mop the kitchen", "Sanitize toys").
 *
 * The director writes the list; whoever signs in on a Chores login ticks it
 * off. Taking a chore off the list only hides it (active = false), so the
 * ticks already made against it stay on the record.
 */
class Chore extends Model
{
    /** The "Where" choices offered when adding a chore (redesign, 17 Dec 2026). */
    public const AREAS = ['Kitchen', 'Toddlers', 'Infants', 'Lunch room', 'Bathrooms', 'Outside'];

    /** Chores still to do today, for the sidebar's "N left". */
    public static function leftToday(): int
    {
        $active = self::query()->where('active', true)->pluck('id');

        return $active->count() - ChoreCheck::query()->whereIn('chore_id', $active)->whereDate('done_on', today()->toDateString())->count();
    }

    protected $fillable = ['name', 'area', 'position', 'active'];

    protected $casts = ['active' => 'boolean'];

    public function checks(): HasMany
    {
        return $this->hasMany(ChoreCheck::class);
    }
}
