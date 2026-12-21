<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One correction or removal of a fridge reading: who, when, old and new, and why. */
class FridgeLogChange extends Model
{
    protected $fillable = ['fridge_log_id', 'user_id', 'action', 'old_fridge', 'old_temperature', 'old_note', 'new_fridge', 'new_temperature', 'new_note', 'reason'];

    protected $casts = ['old_temperature' => 'float', 'new_temperature' => 'float'];

    public function reading(): BelongsTo
    {
        return $this->belongsTo(FridgeLog::class, 'fridge_log_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
