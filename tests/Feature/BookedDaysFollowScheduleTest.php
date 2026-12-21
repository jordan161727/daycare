<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Child;
use App\Models\ScheduleSlot;
use App\Models\User;
use App\Services\DashboardSnapshot;
use App\Services\RoomCounts;
use App\Services\WeekSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA, Dec 2026: Ava Cruz is scheduled Mon, Wed, Fri on her record, but
 * Director Attendance expected her Tuesday and Thursday too. Weeks were
 * copied forward from the week before, so one earlier week with every day
 * ticked outvoted her record for good.
 *
 * Now booked days come from the days on the record, and a day changed by
 * hand on the register wins for that day only.
 */
class BookedDaysFollowScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const LAST_MONDAY = '2026-12-07';

    private const MONDAY = '2026-12-14';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::LAST_MONDAY.' 09:00:00'));
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_a_new_week_follows_the_record_not_the_week_before(): void
    {
        $ava = $this->ava();

        // Last week somebody had her every weekday (as the old copy-forward left it).
        app(WeekSchedule::class)->open(self::LAST_MONDAY);
        ScheduleSlot::where('child_id', $ava->id)->update(['is_scheduled' => true]);

        $this->travelTo(Carbon::parse(self::MONDAY.' 07:00:00'));
        app(WeekSchedule::class)->open(self::MONDAY);

        $this->assertSame(['2026-12-14', '2026-12-16', '2026-12-18'], $this->ticked($ava, self::MONDAY));
    }

    public function test_tuesday_is_not_booked_on_any_page(): void
    {
        $ava = $this->ava();
        app(WeekSchedule::class)->open(self::LAST_MONDAY);
        ScheduleSlot::where('child_id', $ava->id)->update(['is_scheduled' => true]);

        // Tuesday Dec 15, before anybody has opened the week: the fallback agrees.
        $this->travelTo(Carbon::parse('2026-12-15 06:00:00'));
        $this->assertSame([$ava->id => false], RoomCounts::bookedOn(collect([$ava]), '2026-12-15'));
        $this->assertSame(0, app(DashboardSnapshot::class)->for($this->admin, wholeBuilding: true)['scheduled']);

        // Director Attendance opens the week; still not booked.
        $this->actingAs($this->admin)->get(route('attendance.index'))->assertOk();
        $this->assertSame([$ava->id => false], RoomCounts::bookedOn(collect([$ava->fresh()]), '2026-12-15'));
        $this->assertSame([$ava->id => true], RoomCounts::bookedOn(collect([$ava->fresh()]), '2026-12-16'));
        $this->assertSame(0, app(DashboardSnapshot::class)->for($this->admin, wholeBuilding: true)['scheduled']);
    }

    public function test_a_day_ticked_by_hand_wins_for_that_day_only(): void
    {
        $ava = $this->ava();
        $this->travelTo(Carbon::parse(self::MONDAY.' 07:00:00'));
        app(WeekSchedule::class)->open(self::MONDAY);

        // Thursday this week only: booked by hand on the register.
        $this->actingAs($this->admin)->postJson(route('attendance.schedule.update'), [
            'week_start' => self::MONDAY,
            'is_scheduled' => true,
            'slots' => [['child_id' => $ava->id, 'slot_date' => '2026-12-17', 'session' => 'FULL']],
        ])->assertOk();

        // And Friday off, by hand.
        $this->actingAs($this->admin)->postJson(route('attendance.schedule.update'), [
            'week_start' => self::MONDAY,
            'is_scheduled' => false,
            'slots' => [['child_id' => $ava->id, 'slot_date' => '2026-12-18', 'session' => 'FULL']],
        ])->assertOk();

        $this->assertSame(['2026-12-14', '2026-12-16', '2026-12-17'], $this->ticked($ava, self::MONDAY));

        // Re-reading her record leaves the hand changes alone.
        app(WeekSchedule::class)->resyncRegisteredDays($ava);
        $this->assertSame(['2026-12-14', '2026-12-16', '2026-12-17'], $this->ticked($ava, self::MONDAY));

        // Next week is her record again.
        app(WeekSchedule::class)->open('2026-12-21');
        $this->assertSame(['2026-12-21', '2026-12-23', '2026-12-25'], $this->ticked($ava, '2026-12-21'));
    }

    public function test_the_resync_command_puts_open_weeks_right(): void
    {
        $ava = $this->ava();
        $this->travelTo(Carbon::parse(self::MONDAY.' 07:00:00'));
        app(WeekSchedule::class)->open(self::MONDAY);

        // The week as the old copy-forward built it: every weekday.
        ScheduleSlot::where('child_id', $ava->id)->update(['is_scheduled' => true]);
        // She came on Monday. A hand change on Thursday.
        Attendance::create(['child_id' => $ava->id, 'attendance_date' => self::MONDAY, 'session' => 'FULL', 'signed_in_at' => Carbon::parse(self::MONDAY.' 07:40')]);
        ScheduleSlot::where('child_id', $ava->id)->whereDate('slot_date', '2026-12-17')->update(['overridden' => true]);

        $this->artisan('schedule:resync-registered-days', ['--dry-run' => true])
            ->expectsOutput('Would move 1 booked day(s) for 1 child(ren). Nothing changed.')
            ->assertSuccessful();
        $this->assertCount(5, $this->ticked($ava, self::MONDAY));

        $this->artisan('schedule:resync-registered-days')->assertSuccessful();

        // Tuesday off; Thursday kept (by hand); Monday kept (attended).
        $this->assertSame(['2026-12-14', '2026-12-16', '2026-12-17', '2026-12-18'], $this->ticked($ava, self::MONDAY));
    }

    /**
     * The QA retest (15 Dec 2026): the week of Dec 14 was already open with
     * Ava ticked every day. Opening Director Attendance now puts it right —
     * no command needed — and Booked today and the attendance page agree.
     */
    public function test_a_week_already_open_with_every_day_ticked_follows_her_record_once_opened(): void
    {
        $ava = $this->ava();
        $this->travelTo(Carbon::parse(self::MONDAY.' 07:00:00'));
        app(WeekSchedule::class)->open(self::MONDAY);
        // As the old copy-forward left it; and she came on Monday.
        ScheduleSlot::where('child_id', $ava->id)->update(['is_scheduled' => true]);
        Attendance::create(['child_id' => $ava->id, 'attendance_date' => self::MONDAY, 'session' => 'FULL', 'signed_in_at' => Carbon::parse(self::MONDAY.' 07:40')]);

        $this->travelTo(Carbon::parse('2026-12-15 08:00:00'));
        $this->actingAs($this->admin)->get(route('attendance.index'))->assertOk();

        // Expected only Mon, Wed, Fri — Tue Dec 15 to Fri Dec 18 is Wed and Fri.
        $this->assertSame(['2026-12-14', '2026-12-16', '2026-12-18'], $this->ticked($ava, self::MONDAY));
        $this->assertSame(0, app(DashboardSnapshot::class)->for($this->admin, wholeBuilding: true)['scheduled']);
        $this->assertSame([$ava->id => false], RoomCounts::bookedOn(collect([$ava->fresh()]), '2026-12-17'));
    }

    public function test_the_dashboard_and_floor_plan_put_the_week_right_on_their_own(): void
    {
        $ava = $this->ava();
        $this->travelTo(Carbon::parse(self::MONDAY.' 07:00:00'));
        app(WeekSchedule::class)->open(self::MONDAY);
        ScheduleSlot::where('child_id', $ava->id)->update(['is_scheduled' => true]);

        // Thursday: nobody has opened the register, only the Dashboard.
        $this->travelTo(Carbon::parse('2026-12-17 08:00:00'));
        $this->assertSame(0, app(DashboardSnapshot::class)->for($this->admin, wholeBuilding: true)['scheduled']);

        ScheduleSlot::where('child_id', $ava->id)->update(['is_scheduled' => true]);
        $this->actingAs($this->admin)->get(route('floor-plan.index'))->assertOk();
        $this->assertSame(['2026-12-14', '2026-12-16', '2026-12-18'], $this->ticked($ava, self::MONDAY));
    }

    public function test_dss_reads_the_same_days_and_a_register_change_wins_there_too(): void
    {
        $ava = $this->ava();
        $this->travelTo(Carbon::parse(self::MONDAY.' 07:00:00'));
        app(WeekSchedule::class)->open(self::MONDAY);

        // Tuesday booked by hand on the register.
        $this->actingAs($this->admin)->postJson(route('attendance.schedule.update'), [
            'week_start' => self::MONDAY, 'is_scheduled' => true,
            'slots' => [['child_id' => $ava->id, 'slot_date' => '2026-12-15', 'session' => 'FULL']],
        ])->assertOk();

        $row = collect(app(\App\Services\DssAttendance::class)->month(2026, 12, [], false)['rows'])->firstWhere('id', $ava->id);
        $booked = collect($row['cells'])->filter(fn ($cell, $iso) => $iso >= self::MONDAY && $iso <= '2026-12-18' && $cell['st'] !== 'none')->keys()->values()->all();

        $this->assertSame(['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-18'], $booked);
    }

    public function test_a_child_with_no_days_on_record_still_carries_the_week_forward(): void
    {
        $nora = Child::create(['lan' => '1010', 'status' => 'Active', 'first_name' => 'Nora', 'last_name' => 'Hale', 'classroom' => 'PreK', 'birth_date' => '2022-02-01']);

        app(WeekSchedule::class)->open(self::LAST_MONDAY);
        ScheduleSlot::where('child_id', $nora->id)->whereDate('slot_date', '2026-12-08')->update(['is_scheduled' => true]);

        $this->travelTo(Carbon::parse(self::MONDAY.' 07:00:00'));
        app(WeekSchedule::class)->open(self::MONDAY);

        $this->assertSame(['2026-12-15'], $this->ticked($nora, self::MONDAY));
    }

    private function ava(): Child
    {
        return Child::create([
            'lan' => '1003',
            'status' => 'Active',
            'first_name' => 'Ava',
            'last_name' => 'Cruz',
            'classroom' => 'Toddler',
            'classroom_override' => 'Toddler',
            'birth_date' => '2024-05-01',
            'schedule_days' => [1, 3, 5],
            'drop_off_time' => '07:30',
            'pick_up_time' => '17:00',
        ]);
    }

    private function ticked(Child $child, string $weekStart): array
    {
        return ScheduleSlot::where('week_start', $weekStart)->where('child_id', $child->id)->where('is_scheduled', true)
            ->orderBy('slot_date')->pluck('slot_date')->map(fn ($d) => $d->toDateString())->unique()->values()->all();
    }
}
