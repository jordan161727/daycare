<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A line in the activity log with the details behind it (activity_log.metadata),
 * for the parent onboarding events: invite sent or resent, parent linked,
 * unlinked or edited, primary changed, call or text tapped, note saved.
 *
 * The metadata names records by id. It never carries a phone number in full
 * or an invite's token — the log is read by more people than the numbers are.
 */
class AuditTrail
{
    public static function record(string $event, string $text, ?object $subject = null, ?string $subjectName = null, array $metadata = [], ?User $actor = null): void
    {
        $actor ??= auth()->user() instanceof User ? auth()->user() : null;

        DB::table('activity_log')->insert([
            'actor_id' => $actor?->id,
            'actor_name' => $actor ? mb_substr($actor->name, 0, 120) : 'System',
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject->id ?? null,
            'subject_name' => $subjectName !== null ? mb_substr($subjectName, 0, 160) : null,
            'event' => mb_substr($event, 0, 20),
            'text' => mb_substr($text, 0, 400),
            'metadata' => $metadata === [] ? null : json_encode($metadata),
            'occurred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
