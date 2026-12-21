<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Which workspace a member of staff worked in, from when to when (App\Services\StaffRoles). */
class RoleLog extends Model
{
    protected $fillable = ['staff_id', 'role', 'source', 'started_at', 'ended_at'];

    /** Picked at the staff time clock rather than after signing in. */
    public const SOURCE_KIOSK = 'kiosk';

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }
}
