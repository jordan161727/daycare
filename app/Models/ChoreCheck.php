<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A chore done on a day: by whom, and when they ticked it. One per chore a day. */
class ChoreCheck extends Model
{
    protected $fillable = ['chore_id', 'done_on', 'user_id', 'done_at'];

    protected $casts = [
        'done_on' => 'date:Y-m-d',
        'done_at' => 'datetime',
    ];

    public function chore(): BelongsTo
    {
        return $this->belongsTo(Chore::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
