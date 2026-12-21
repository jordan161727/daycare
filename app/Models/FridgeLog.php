<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A fridge or freezer reading, in °F. A food-safety record: corrected or
 * removed with a reason, never lost — a removed one is hidden (removed_at)
 * and each change is a FridgeLogChange.
 */
class FridgeLog extends Model
{
    /** Safe at or below these (°F): a fridge 41, a freezer 0. */
    public const FRIDGE_MAX = 41.0;

    public const FREEZER_MAX = 0.0;

    protected $fillable = ['fridge', 'temperature', 'logged_at', 'user_id', 'note'];

    protected $casts = ['temperature' => 'float', 'logged_at' => 'datetime', 'removed_at' => 'datetime'];

    public function changes(): HasMany
    {
        return $this->hasMany(FridgeLogChange::class)->oldest();
    }

    /** Readings still on the log. */
    public function scopeShown(Builder $query): Builder
    {
        return $query->whereNull('removed_at');
    }

    /**
     * Who may correct or remove it: the director, or whoever logged it, on
     * the day they logged it. ($role is the workspace they are in.)
     */
    public function changeableBy(User $user, ?string $role): bool
    {
        if ($this->removed_at !== null || ! in_array($role, ['kitchen', 'director'], true)) {
            return false;
        }

        return $role === 'director' || ($this->user_id === $user->id && $this->logged_at->isSameDay(now()));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isFreezer(): bool
    {
        return str_contains(strtolower($this->fridge), 'freez');
    }

    /** Too warm to be safe. */
    public function isOutOfRange(): bool
    {
        return $this->temperature > ($this->isFreezer() ? self::FREEZER_MAX : self::FRIDGE_MAX);
    }
}
