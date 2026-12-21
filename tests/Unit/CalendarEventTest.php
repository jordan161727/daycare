<?php

namespace Tests\Unit;

use App\Models\CalendarEvent;
use Tests\TestCase;

/**
 * How a calendar entry reads on the page, in the app and in the announcement
 * text, and whom it concerns — asked of the model with nothing saved.
 */
class CalendarEventTest extends TestCase
{
    private function event(array $attrs): CalendarEvent
    {
        return new CalendarEvent($attrs + ['kind' => 'event', 'title' => 'Picture day', 'starts_on' => '2026-12-04']);
    }

    public function test_times_read_for_an_event_and_an_early_close(): void
    {
        $this->assertSame('9:30 AM – 11:00 AM', $this->event(['start_time' => '09:30', 'end_time' => '11:00'])->timeLabel());
        $this->assertSame('From 9:30 AM', $this->event(['start_time' => '09:30'])->timeLabel());
        $this->assertNull($this->event([])->timeLabel(), 'all day');
        $this->assertSame('Closes 3:00 PM', $this->event(['kind' => 'early_close', 'end_time' => '15:00'])->timeLabel());
    }

    public function test_dates_read_as_one_day_or_a_range(): void
    {
        $this->assertSame('Friday, Dec 4', $this->event([])->datesLabel());
        $this->assertSame('Friday, Dec 4', $this->event(['ends_on' => '2026-12-04'])->datesLabel());
        $this->assertSame('Mon, Dec 28 – Fri, Jan 1', $this->event(['starts_on' => '2026-12-28', 'ends_on' => '2027-01-01'])->datesLabel());
    }

    public function test_which_days_it_covers(): void
    {
        $break = $this->event(['starts_on' => '2026-12-28', 'ends_on' => '2027-01-01']);
        $this->assertTrue($break->coversDay('2026-12-28'));
        $this->assertTrue($break->coversDay('2026-12-31'));
        $this->assertTrue($break->coversDay('2027-01-01'));
        $this->assertFalse($break->coversDay('2027-01-02'));
        $this->assertTrue($this->event([])->coversDay('2026-12-04'));
        $this->assertFalse($this->event([])->coversDay('2026-12-05'));
    }

    public function test_whom_it_concerns(): void
    {
        $all = $this->event([]);
        $trip = $this->event(['rooms' => ['PreK', 'UPK-4']]);

        $this->assertSame('All rooms', $all->roomsLabel());
        $this->assertTrue($all->concernsAny(['Toddler']));
        $this->assertTrue($all->concernsAny([]), 'the whole centre concerns everyone');
        $this->assertSame('PreK, UPK-4', $trip->roomsLabel());
        $this->assertTrue($trip->concernsAny(['Toddler', 'PreK']));
        $this->assertFalse($trip->concernsAny(['Toddler']));
    }

    public function test_the_announcement_text(): void
    {
        $this->assertSame('Picture day · Friday, Dec 4, 9:00 AM – 11:00 AM. Best smiles!',
            $this->event(['start_time' => '09:00', 'end_time' => '11:00', 'detail' => 'Best smiles!'])->announcementText());
        $this->assertSame('Picture day · Friday, Dec 4.', $this->event([])->announcementText());
        $this->assertSame('Early close Wednesday, Dec 23: we close at 3:00 PM.',
            $this->event(['kind' => 'early_close', 'title' => 'Early close', 'starts_on' => '2026-12-23', 'end_time' => '15:00'])->announcementText());
        $this->assertSame('Staff training. Early close Wednesday, Dec 23: we close at 1:00 PM. Pick up by 1.',
            $this->event(['kind' => 'early_close', 'title' => 'Staff training', 'starts_on' => '2026-12-23', 'end_time' => '13:00', 'detail' => 'Pick up by 1.'])->announcementText());
    }
}
