<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A call, a text or a note about one of a child's parents, by a member of
 * staff — a line in the child card's Contact history. The staff member's
 * name and role, and the parent's name, are frozen on the row.
 */
class ParentContactLog extends Model
{
    public const CALL = 'call';

    public const SMS = 'sms';

    public const NOTE = 'note';

    public const TYPES = [self::CALL, self::SMS, self::NOTE];

    protected $fillable = [
        'child_id', 'person_id', 'parent_name',
        'staff_id', 'staff_name', 'staff_role', 'type', 'note',
    ];

    public function child(): BelongsTo
    {
        return $this->belongsTo(Child::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }
}
