<?php

namespace App\Services;

use App\Models\CalendarEvent;
use App\Models\ChildPerson;
use App\Models\Message;
use App\Models\MessageThread;
use App\Models\User;
use App\Notifications\StaffNotice;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * What rings the bell in the top bar (Dec 2026), and for whom.
 *
 *  - A parent's message, by text or from the app. The office hears about
 *    every one; a teacher only the Room conversations of their own rooms,
 *    the same rule as the Messages page (an Office conversation is tuition
 *    and DSS, the office's alone). Several messages in one conversation make
 *    one line that counts them, and opening the conversation reads it.
 *  - The calendar: an event, early close or closed day added, changed,
 *    moved or cancelled by the office (not to whoever did it), and on the
 *    morning itself a reminder of what is on today.
 *  - Children's birthdays (App\Services\Birthdays): the office, and the
 *    child's room.
 *
 * In the app only: nothing here texts, emails or pushes anyone.
 */
class StaffNotices
{
    /**
     * Who the bell is for: the office and teachers, not Kitchen or Chores
     * logins, nor anyone whose employment is Inactive.
     *
     * @return Collection<int, User>
     */
    public function audience(): Collection
    {
        return User::query()
            ->whereIn('role', ['admin', 'teacher'])
            ->where(fn ($q) => $q->whereNull('employment')->orWhere('employment', '!=', 'INACTIVE'))
            ->get()
            ->reject(fn (User $user) => $user->isLimitedLogin())
            ->values();
    }

    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= rescue(fn () => Schema::hasTable('notifications'), false, false);
    }

    /* ---- parents' messages ---- */

    public static function messageKey(MessageThread $thread): string
    {
        return 'message:'.$thread->getKey();
    }

    /** A message has come in from a parent. */
    public function parentMessage(Message $message): void
    {
        if ($message->direction !== Message::IN || ! self::ready()) {
            return;
        }

        $thread = $message->thread()->with('child')->first();
        if (! $thread) {
            return;
        }

        $from = $message->person?->name ?: 'A parent';
        $child = $thread->child;
        $relation = $child && $message->person_id
            ? ChildPerson::where('child_id', $child->id)->where('person_id', $message->person_id)->value('relationship')
            : null;
        $about = $child ? trim(($relation ? $child->first_name.'\'s '.Str::lower($relation) : 'about '.$child->first_name)) : null;
        $said = filled($message->body) ? '"'.Str::limit(preg_replace('/\s+/', ' ', $message->body), 80).'"' : '📷 Photo';
        $key = self::messageKey($thread);

        foreach ($this->audience() as $user) {
            if (! MessageThread::visibleTo($user)->whereKey($thread->id)->exists()) {
                continue;
            }

            // One unread line per conversation, counting its messages.
            $open = DatabaseNotification::query()
                ->where('notifiable_type', $user->getMorphClass())
                ->where('notifiable_id', $user->getKey())
                ->whereNull('read_at')
                ->where('data->key', $key)
                ->first();
            $count = $open ? ((int) ($open->data['count'] ?? 1)) + 1 : 1;

            $data = [
                'kind' => 'message',
                'key' => $key,
                'icon' => '💬',
                'count' => $count,
                'title' => ($count > 1 ? $count.' new messages from ' : 'New message from ').$from.($about ? ' ('.$about.')' : ''),
                'detail' => ($thread->kind === MessageThread::OFFICE ? 'Office · ' : ($thread->classroom ? $thread->classroom.' · ' : '')).$said,
                'thread_id' => $thread->id,
                'url' => route('messages.index', ['thread' => $thread->id]),
            ];

            if ($open) {
                $open->forceFill(['data' => $data, 'created_at' => now(), 'updated_at' => now()])->save();
            } else {
                $user->notify(new StaffNotice($data));
            }
        }
    }

    /** Opening a conversation reads its line under the bell too. */
    public function readThread(MessageThread $thread, User $user): void
    {
        if (! self::ready()) {
            return;
        }

        $user->unreadNotifications()->where('data->key', self::messageKey($thread))->update(['read_at' => now()]);
    }

    /* ---- the calendar ---- */

    /**
     * The office added, changed, moved or cancelled an entry.
     *
     * @param  'added'|'changed'|'moved'|'cancelled'  $what
     */
    public function calendarChanged(CalendarEvent $event, string $what, ?User $by): void
    {
        if (! self::ready()) {
            return;
        }

        $icon = $event->isEarlyClose() ? '⏰' : '📅';
        $title = match ($what) {
            'added' => 'New on the calendar: '.$event->title,
            'moved' => $event->title.' moved to '.$event->datesLabel(),
            'cancelled' => 'Cancelled: '.$event->title,
            default => 'Changed: '.$event->title,
        };
        $detail = $event->datesLabel().($event->timeLabel() ? ' · '.$event->timeLabel() : '').($event->forWholeCentre() ? '' : ' · '.$event->roomsLabel());

        $this->toStaff(
            fn (User $user) => $user->isAdmin() || $event->concernsAny($user->assignedClassrooms()),
            ['kind' => 'event', 'key' => 'event:'.$event->id.':'.$what.':'.now()->timestamp, 'icon' => $what === 'cancelled' ? '🗑️' : $icon, 'title' => $title, 'detail' => $detail,
                'url' => route('calendar.index', ['month' => $event->starts_on->format('Y-m')])],
            $by,
        );
    }

    /**
     * The office closed one or more days.
     *
     * @param  array<int, string>  $days  Y-m-d
     */
    public function centreClosed(array $days, ?string $reason, ?User $by): void
    {
        if ($days === [] || ! self::ready()) {
            return;
        }

        $first = Carbon::parse($days[0]);
        $last = Carbon::parse(end($days));
        $when = $first->isSameDay($last) ? $first->format('l, M j') : $first->format('M j').' – '.$last->format('M j');

        $this->toStaff(
            fn () => true,
            ['kind' => 'closed', 'key' => 'closed:'.implode(',', $days).':'.now()->timestamp, 'icon' => '🚫', 'title' => 'Center closed: '.($reason ?: $when), 'detail' => $when,
                'url' => route('calendar.index', ['month' => $first->format('Y-m')])],
            $by,
        );
    }

    /**
     * The morning reminder of today's events and early closes. Safe to run
     * again: each person hears about each one once a day.
     *
     * @return int how many notices were written
     */
    public function eventsToday(Carbon $day): int
    {
        if ($day->isWeekend() || ! self::ready()) {
            return 0;
        }

        $written = 0;
        $date = $day->toDateString();
        foreach (CalendarEvent::betweenDates($day, $day)->get()->filter(fn (CalendarEvent $e) => $e->coversDay($date)) as $event) {
            $key = 'event-today:'.$event->id.':'.$date;
            $written += $this->toStaff(
                fn (User $user) => $user->isAdmin() || $event->concernsAny($user->assignedClassrooms()),
                ['kind' => 'event', 'key' => $key, 'icon' => $event->isEarlyClose() ? '⏰' : '📅',
                    'title' => $event->isEarlyClose() ? 'Early close today'.($event->timeLabel() ? ' · '.$event->timeLabel() : '') : 'Today: '.$event->title.($event->timeLabel() ? ' · '.$event->timeLabel() : ''),
                    'detail' => $event->forWholeCentre() ? 'Whole center' : $event->roomsLabel(),
                    'url' => route('calendar.index', ['month' => $day->format('Y-m')])],
                null,
                once: true,
            );
        }

        return $written;
    }

    /**
     * Everything that happens each weekday morning: birthdays and today's
     * events. The scheduler runs it, and the bell runs it too on the first
     * page of the day.
     */
    public function morning(Carbon $day): int
    {
        return app(Birthdays::class)->notify($day) + $this->eventsToday($day);
    }

    /**
     * Write one notice to each member of staff it concerns, not to whoever
     * caused it. With $once, nobody gets the same key twice.
     */
    private function toStaff(callable $concerns, array $data, ?User $by, bool $once = false): int
    {
        $written = 0;
        foreach ($this->audience() as $user) {
            if (($by && $user->is($by)) || ! $concerns($user)) {
                continue;
            }
            if ($once && DatabaseNotification::query()
                ->where('notifiable_type', $user->getMorphClass())
                ->where('notifiable_id', $user->getKey())
                ->where('data->key', $data['key'])
                ->exists()) {
                continue;
            }

            $user->notify(new StaffNotice($data));
            $written++;
        }

        return $written;
    }
}
