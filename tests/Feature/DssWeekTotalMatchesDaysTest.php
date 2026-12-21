<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA, Dec 2026: for Dec 14–18 Adkins, Declan read 12.5 h, but the four days
 * shown added up to 10 h (4 × 2.5); Monday read "no time" and was counted
 * anyway. The week now adds up the hours the row shows, and a planned figure
 * says it is planned. Planned hours never reach the KinderConnect file.
 */
class DssWeekTotalMatchesDaysTest extends TestCase
{
    use RefreshDatabase;

    private User $ray;

    private Child $declan;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('daycare.dss.users', 'ray@example.com');
        $this->ray = User::create(['name' => 'Ray K', 'email' => 'ray@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->declan = Child::create([
            'lan' => '1020', 'first_name' => 'Declan', 'last_name' => 'Adkins', 'status' => 'Active',
            'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01',
            'dss_cin' => 'AD11223F', 'dss_case_no' => 'S1100999A', 'expected_hours_per_week' => 12.5,
            'drop_off_time' => '08:00', 'pick_up_time' => '10:30', 'schedule_days' => [1, 2, 3, 4, 5],
        ]);
    }

    public function test_a_monday_reading_no_time_is_not_in_the_total(): void
    {
        // Monday morning, before Declan has come in.
        $this->travelTo(Carbon::parse('2026-12-14 09:00:00', config('app.timezone')));

        $row = $this->row();

        $this->assertSame('no time', $row['cells']['2026-12-14']['lines'][0]['t']);
        foreach (['2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18'] as $day) {
            $this->assertSame('plan', $row['cells'][$day]['st']);
        }

        $week = $row['weeks']['2026-12-14'];
        $this->assertSame('10', $week['big'], 'four planned days of 2.5 h, and nothing for Monday');
        $this->assertStringContainsString('planned', $week['small']);
        $this->assertStringContainsString('0 h recorded, 10 h if the rest goes as planned', $week['tip']);
    }

    public function test_recorded_and_planned_are_told_apart(): void
    {
        $this->sign('2026-12-14', '08:00', '10:30');
        // Tuesday noon: Monday recorded, Tuesday "no time", Wed–Fri planned.
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', config('app.timezone')));

        $week = $this->row()['weeks']['2026-12-14'];

        $this->assertSame('2.5', $week['big'], 'recorded hours are the big figure');
        $this->assertSame('→10 planned / 12.5', $week['small'], '2.5 recorded + 7.5 planned; Tuesday counts for nothing');
    }

    public function test_planned_hours_never_reach_the_kinderconnect_file(): void
    {
        $this->sign('2026-12-14', '08:00', '10:30');
        $this->travelTo(Carbon::parse('2026-12-16 12:00:00', config('app.timezone')));

        $json = $this->actingAs($this->ray)
            ->get(route('dss.export', ['month' => '2026-12', 'format' => 'json']))
            ->assertOk()->json();

        $dates = collect($json['records'])->where('last', 'Adkins')->pluck('date')->all();

        // Monday, with real times. Not Tuesday ("no time"), not today, not the planned days ahead.
        $this->assertSame(['12/14/2026'], $dates);
    }

    private function row(): array
    {
        $json = $this->actingAs($this->ray)->getJson(route('dss.grid', ['month' => '2026-12']))->assertOk()->json();

        return collect($json['rows'])->firstWhere('id', $this->declan->id);
    }

    private function sign(string $date, string $in, string $out): void
    {
        Attendance::create([
            'child_id' => $this->declan->id, 'attendance_date' => $date, 'session' => 'FULL',
            'signed_in_at' => Carbon::parse($date.' '.$in, config('app.timezone')),
            'signed_out_at' => Carbon::parse($date.' '.$out, config('app.timezone')),
        ]);
    }
}
