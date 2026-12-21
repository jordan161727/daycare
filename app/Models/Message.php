<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One text in a thread: out from the centre, or in from a parent.
 *
 * An outgoing text to a room or to everyone is one message per thread it
 * landed in, tied together by broadcast_key, so each family's conversation
 * reads whole and the announcement still knows how many it reached.
 */
class Message extends Model
{
    /*
     * Archived, not deleted: an archived message is off every thread and
     * count but kept, and data_cleanup_log can restore it (Nov 2026).
     */
    use \Illuminate\Database\Eloquent\SoftDeletes;

    public const DELETED_AT = 'archived_at';

    public const OUT = 'out';

    public const IN = 'in';

    /** How it travelled: a text, or the parent app. */
    public const SMS = 'sms';

    public const APP = 'app';

    protected $fillable = ['thread_id', 'direction', 'channel', 'body', 'user_id', 'person_id', 'media', 'broadcast_key', 'delivered', 'skipped', 'sent_to', 'sent_at', 'urgent'];

    protected $casts = [
        // Urgent (9 Dec 2026): to the app and by text too.
        'urgent' => 'boolean',
        'media' => 'array',
        'skipped' => 'array',
        // Who it went to, by name: [{name, rel}, ...] (24 Nov 2026).
        'sent_to' => 'array',
        'sent_at' => 'datetime',
        'delivered' => 'integer',
    ];

    public function thread(): BelongsTo
    {
        return $this->belongsTo(MessageThread::class, 'thread_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function isOut(): bool
    {
        return $this->direction === self::OUT;
    }
}
