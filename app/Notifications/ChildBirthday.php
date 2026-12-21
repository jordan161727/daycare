<?php

namespace App\Notifications;

use App\Models\Child;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * "🎂 Ava Rivera turns 3 today", under the bell (App\Services\Birthdays).
 *
 * The database channel only: this never becomes a text or an email.
 */
class ChildBirthday extends Notification
{
    public function __construct(
        public Child $child,
        public Carbon $date,
        public int $turns,
        public Carbon $sentOn,
    ) {}

    /** One notice per person per child per birthday. */
    public static function keyFor(Child $child, Carbon $date): string
    {
        return 'birthday:'.$child->getKey().':'.$date->toDateString();
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $name = trim($this->child->first_name.' '.$this->child->last_name);

        return [
            'kind' => 'birthday',
            'key' => self::keyFor($this->child, $this->date),
            'icon' => '🎂',
            'child_id' => $this->child->getKey(),
            'child_name' => $name,
            'room' => $this->child->classroom,
            'date' => $this->date->toDateString(),
            'turns' => $this->turns,
            'title' => '🎂 '.$name.' turns '.$this->turns.' '.$this->whenWord(),
            'detail' => trim(($this->child->classroom ? $this->child->classroom.' · ' : '').$this->date->format('l, F j')),
            'url' => route('calendar.index', ['month' => $this->date->format('Y-m')]).'#birthday-'.$this->child->getKey(),
        ];
    }

    /** "today", "tomorrow" or "on Sunday", as seen from the morning it was sent. */
    private function whenWord(): string
    {
        $days = (int) $this->sentOn->copy()->startOfDay()->diffInDays($this->date->copy()->startOfDay());

        return match (true) {
            $days <= 0 => 'today',
            $days === 1 => 'tomorrow',
            default => 'on '.$this->date->format('l'),
        };
    }
}
