<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * One line under the bell (App\Services\StaffNotices): a parent's message,
 * something new on the calendar, today's event. Birthdays have their own
 * class (ChildBirthday) but read the same way.
 *
 * The database channel only: this never becomes a text or an email.
 *
 * @param  array{kind: string, key: string, icon: string, title: string, detail?: string, url: string}  $data
 */
class StaffNotice extends Notification
{
    public function __construct(public array $data) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return $this->data;
    }
}
