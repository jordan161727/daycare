<?php

namespace App\Services;

use App\Models\Child;
use App\Models\User;
use App\Notifications\ChildBirthday;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Children's birthdays (Dec 2026): worked out from the date of birth already
 * on each record, never typed in twice.
 *
 *  - The staff Calendar shows them. A teacher sees the children in their own
 *    rooms; the office sees everyone. They are not calendar entries, so
 *    they never reach the parent app: one family has no business knowing
 *    another child's date of birth.
 *  - Each weekday morning the same people get a notice under the bell. On a
 *    Friday that notice also covers Saturday and Sunday, so a weekend
 *    birthday can still be celebrated in the room.
 *
 * In the app only: no text, no email.
 */
class Birthdays
{
    /**
     * Every active child's birthday falling between two dates, in date order.
     *
     * A child born on 29 February has theirs on the 28th in other years.
     *
     * @return Collection<int, array{child: Child, date: Carbon, turns: int, room: ?string, name: string}>
     */
    public function between(Carbon $from, Carbon $to, ?User $for = null): Collection
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();

        return Child::query()
            ->where('status', 'Active')
            ->where(fn ($q) => $q->whereNotNull('birth_date')->orWhereNotNull('dob'))
            ->get()
            ->filter(fn (Child $child) => $for === null || $for->canAccessClassroom($child->classroom))
            ->flatMap(function (Child $child) use ($from, $to) {
                $born = $child->birthDate();
                if ($born === null || $born->gt($to)) {
                    return [];
                }

                $found = [];
                for ($year = $from->year; $year <= $to->year; $year++) {
                    $day = self::birthdayIn($born, $year);
                    if ($day->betweenIncluded($from, $to) && $day->gt($born)) {
                        $found[] = [
                            'child' => $child,
                            'date' => $day,
                            'turns' => $year - $born->year,
                            'room' => $child->classroom,
                            'name' => trim($child->first_name.' '.$child->last_name),
                        ];
                    }
                }

                return $found;
            })
            ->sortBy(fn (array $b) => $b['date']->toDateString().' '.$b['name'])
            ->values();
    }

    /** The day a birthday falls on in a given year (29 Feb → 28 Feb off leap years). */
    public static function birthdayIn(Carbon $born, int $year): Carbon
    {
        $day = ($born->month === 2 && $born->day === 29 && ! Carbon::create($year)->isLeapYear()) ? 28 : $born->day;

        return Carbon::create($year, $born->month, $day)->startOfDay();
    }

    /**
     * The days a morning notice on $day speaks for: just that day, or on a
     * Friday the whole weekend. Nothing is sent on a Saturday or Sunday.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public static function noticeWindow(Carbon $day): ?array
    {
        $day = $day->copy()->startOfDay();
        if ($day->isWeekend()) {
            return null;
        }

        return [$day, $day->isFriday() ? $day->copy()->addDays(2) : $day->copy()];
    }

    /**
     * Who hears about a child's birthday: the office, and the teachers of
     * that child's room. Not Kitchen or Chores logins (they never see the
     * calendar), nor anyone whose employment is Inactive.
     *
     * @return Collection<int, User>
     */
    public function audience(): Collection
    {
        return app(StaffNotices::class)->audience();
    }

    /**
     * The morning notices for $day. Safe to run again: each person hears
     * about each child's birthday once.
     *
     * @return int how many notices were written
     */
    public function notify(Carbon $day): int
    {
        $window = self::noticeWindow($day);
        if ($window === null || ! Schema::hasTable('notifications')) {
            return 0;
        }

        $birthdays = $this->between(...$window);
        if ($birthdays->isEmpty()) {
            return 0;
        }

        $written = 0;
        foreach ($this->audience() as $user) {
            foreach ($birthdays as $birthday) {
                if (! $user->canAccessClassroom($birthday['room'])) {
                    continue;
                }

                $key = ChildBirthday::keyFor($birthday['child'], $birthday['date']);
                $already = DatabaseNotification::query()
                    ->where('notifiable_type', $user->getMorphClass())
                    ->where('notifiable_id', $user->getKey())
                    ->where('type', ChildBirthday::class)
                    ->where('data->key', $key)
                    ->exists();
                if ($already) {
                    continue;
                }

                $user->notify(new ChildBirthday($birthday['child'], $birthday['date'], $birthday['turns'], $day));
                $written++;
            }
        }

        return $written;
    }
}
