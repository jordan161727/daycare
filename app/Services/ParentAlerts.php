<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\ChildPerson;
use App\Models\HealthAudit;
use App\Models\ParentNotificationPref;
use App\Models\SymptomCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells a child's parents, by push to the app, about a drop-off or pick-up
 * health check that found something (17 Nov 2026). The register's comments
 * are staff only since 18 Dec 2026: messaging is the Messages tab's job. The same people the app shows that child to
 * (ParentPortal: Texts ticked, no restriction, child Active or Pending), less
 * anyone who switched "Daily report" notifications off.
 *
 * A push that fails is logged and forgotten: a teacher saving a note must
 * never be stopped by a parent's phone.
 */
class ParentAlerts
{
    public function __construct(private ParentPush $push) {}

    /** A health check was recorded. Only a symptom (anything but Normal) is worth a push. */
    public function health(Attendance $attendance, string $direction, ?int $code, ?string $note): void
    {
        if (! SymptomCode::isSick($code)) {
            return;
        }

        $this->safely(function () use ($attendance, $direction, $code, $note) {
            $child = $attendance->child()->first();
            if (! $child) {
                return;
            }
            $label = SymptomCode::find($code)?->label ?? 'Symptom '.$code;
            $when = $direction === HealthAudit::OUT ? 'at pick-up' : 'at drop-off';
            $body = 'Health check '.$when.': '.$label.($note ? ' — '.Str::limit($note, 100) : '');

            $this->send($attendance->child_id, $child->first_name.' · Health', $body, $this->dayOf($attendance->attendance_date));
        });
    }

    /** The parents the app shows this child to, who want daily-report pushes. @return list<int> */
    public function familyOf(int $childId): array
    {
        // Only the child's App parent uses the app (24 Nov 2026).
        $onRoll = \App\Models\Child::whereKey($childId)->whereIn('status', ParentPortal::CHILD_STATUSES)->exists();
        $appParent = $onRoll ? AppParent::of(ChildPerson::where('child_id', $childId)->get())['link']?->person_id : null;
        $ids = $appParent ? [$appParent] : [];

        return ParentNotificationPref::wanting($ids, 'daily');
    }

    private function send(int $childId, string $title, string $body, string $date): void
    {
        // data.kind tells the app to open the Daily report on that day, not a conversation.
        $this->push->send($this->familyOf($childId), $title, $body, ['kind' => 'daily', 'child_id' => $childId, 'date' => $date]);
    }

    private function dayOf($date): string
    {
        return $date ? Carbon::parse($date)->toDateString() : now(config('app.timezone'))->toDateString();
    }

    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            Log::warning('[parent-alerts] push not sent: '.$e->getMessage());
        }
    }
}
