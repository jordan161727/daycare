<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Child;
use App\Models\User;
use App\Services\ChildPresence;
use App\Services\DashboardSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA, Dec 2026: a child clocked in and then out still read "1 in" on
 * Director Attendance ("All rooms, 1 of 118 in", "Toddler, 1 of 10 in")
 * while the dashboard and Teacher Attendance said 0 in, 1 checked out.
 *
 * The register's figure meant "arrived today" and now says so; "here now"
 * on every page is ChildPresence.
 */
class HereNowMatchesEveryPageTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-15';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::TODAY.' 11:00:00', config('app.timezone')));
    }

    public function test_a_child_who_has_gone_home_is_arrived_but_not_here(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $gone = $this->child('Ava', '1003');
        $here = $this->child('Liam', '1004');

        $this->signIn($gone, '07:40', '10:15');
        $this->signIn($here, '08:05');

        $register = $this->actingAs($admin)->get(route('attendance.index'))->assertOk();
        $counts = $register->viewData('dayCounts');

        $this->assertSame(2, $counts['in'], 'arrived today, gone home or not');
        $this->assertSame(1, $counts['here'], 'on the premises now');
        $register->assertSee('arrived</span>', false)
            ->assertSee('here now</span>', false)
            ->assertDontSee('</b> in</span>', false);

        $dashboard = app(DashboardSnapshot::class)->for($admin, wholeBuilding: true);
        $this->assertSame(1, $dashboard['in']);
        $this->assertSame(1, $dashboard['out']);
    }

    public function test_the_room_chips_say_here_now_today(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->signIn($this->child('Ava', '1003'), '07:40', '10:15');

        $html = $this->actingAs($admin)->get(route('attendance.index'))->getContent();

        // Today the chips count who is here, by the getter that reads isHere().
        $this->assertStringContainsString("get chipWord() { return this.countingToday ? ' here now' : ' arrived'; }", $html);
        $this->assertStringContainsString('return this.countingToday ? this.isHere(child) : this.hasAnyAttendanceForDate(child.id, this.countDate);', $html);
        $this->assertStringNotContainsString("+ ' in'\"", $html);
    }

    public function test_another_day_has_no_here_now(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->signIn($this->child('Ava', '1003'), '07:40', '10:15');

        $this->travelTo(Carbon::parse('2026-12-16 09:00:00', config('app.timezone')));
        $counts = $this->actingAs($admin)->get(route('attendance.index', ['date' => self::TODAY]))->viewData('dayCounts');

        $this->assertSame(1, $counts['in']);
        $this->assertNull($counts['here']);
    }

    public function test_the_one_rule(): void
    {
        $child = $this->child('Ava', '1003');
        $row = fn (?string $out, string $session = 'FULL') => new Attendance(['session' => $session, 'signed_in_at' => now()->subHours(3), 'signed_out_at' => $out ? now() : null]);

        $this->assertSame(ChildPresence::IN, ChildPresence::stateOf($child, collect([$row(null)]), true, false));
        $this->assertSame(ChildPresence::OUT, ChildPresence::stateOf($child, collect([$row('out')]), true, false));
        $this->assertSame(ChildPresence::EXPECTED, ChildPresence::stateOf($child, collect(), true, false));
        $this->assertSame(ChildPresence::ABSENT, ChildPresence::stateOf($child, collect(), true, true));
        $this->assertSame(ChildPresence::NONE, ChildPresence::stateOf($child, collect(), false, false));

        $this->assertTrue(ChildPresence::hereFromSessions(['FULL' => '7:40a'], []));
        $this->assertFalse(ChildPresence::hereFromSessions(['FULL' => '7:40a'], ['FULL' => '10:15a']));
        // AM done, PM in: here.
        $this->assertTrue(ChildPresence::hereFromSessions(['AM' => '7:40a', 'PM' => '3:10p'], ['AM' => '8:30a']));
    }

    private function child(string $first, string $lan): Child
    {
        return Child::create(['lan' => $lan, 'status' => 'Active', 'first_name' => $first, 'last_name' => 'Cruz', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'birth_date' => '2024-05-01', 'schedule_days' => [1, 2, 3, 4, 5]]);
    }

    private function signIn(Child $child, string $in, ?string $out = null): void
    {
        $tz = config('app.timezone');
        Attendance::create([
            'child_id' => $child->id,
            'attendance_date' => self::TODAY,
            'session' => 'FULL',
            'signed_in_at' => Carbon::parse(self::TODAY.' '.$in, $tz),
            'signed_out_at' => $out ? Carbon::parse(self::TODAY.' '.$out, $tz) : null,
        ]);
    }
}
