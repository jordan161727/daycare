<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA, 15 Dec 2026: Liam Diaz was in 1:45p–1:46p and 3:00p–3:01p on Dec 14.
 * The check-in card said 2m; Reports → Child attendance said 1h 16m, first
 * in to last out, the trip out between counted as time here. DSS and its
 * KinderConnect file did the same. Each now adds up the visits.
 */
class ReportHoursSumVisitsTest extends TestCase
{
    use RefreshDatabase;

    private User $ray;

    private Child $liam;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        config()->set('daycare.dss.users', 'ray@example.com');

        $this->ray = User::create(['name' => 'Ray K', 'email' => 'ray@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->liam = Child::create([
            'lan' => '1004', 'first_name' => 'Liam', 'last_name' => 'Diaz', 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler',
            'dob' => '2024-03-01', 'dss_cin' => 'LD11223K', 'dss_case_no' => 'S1100199A', 'expected_hours_per_week' => 45,
            'drop_off_time' => '08:00', 'pick_up_time' => '17:30', 'schedule_days' => [1, 2, 3, 4, 5],
        ]);

        // One row, first in 1:45p, last out 3:01p, and the trip out between.
        $row = Attendance::create([
            'child_id' => $this->liam->id, 'attendance_date' => '2026-12-14', 'session' => 'FULL',
            'signed_in_at' => $this->at('13:45:07'), 'signed_out_at' => $this->at('15:01:57'),
        ]);
        $row->returns()->create(['left_at' => $this->at('13:46:07'), 'returned_at' => $this->at('15:00:53'), 'performed_by' => $this->ray->id]);
    }

    public function test_two_visits_with_a_gap_count_the_sum_of_the_visits(): void
    {
        $row = Attendance::first();
        $this->assertSame(2, $row->minutesPresent());
        $this->assertCount(2, $row->visits());
    }

    public function test_the_child_attendance_report_and_its_csv_add_up_the_visits(): void
    {
        $html = $this->actingAs($this->ray)->get(route('reports.index', ['report' => 'child', 'month' => '2026-12']))->assertOk()->getContent();
        $this->assertStringContainsString('<td class="tt">0h 02m</td>', $html);
        $this->assertStringNotContainsString('1h 16m', $html);
        // First in / last out stay on the cell; the visits and the real time are on it too.
        $this->assertStringContainsString('data-visits="1:45p–1:46p, 3:00p–3:01p · 0h 02m"', $html);

        $csv = $this->actingAs($this->ray)->get(route('reports.export', ['report' => 'child', 'month' => '2026-12']))->getContent();
        $this->assertStringContainsString('Toddler,Diaz,Liam,12/14/2026,Present,1:45p,3:01p,0.03,"1:45p–1:46p, 3:00p–3:01p"', $csv);
    }

    public function test_dss_hours_and_the_kinderconnect_file_take_each_visit(): void
    {
        $csv = $this->actingAs($this->ray)->get(route('dss.export', ['month' => '2026-12', 'abs' => 0]))->assertOk()->getContent();
        $this->assertStringContainsString('12/14/2026,Full day,1:45 PM,1:46 PM,N', $csv);
        $this->assertStringContainsString('12/14/2026,Full day,3:00 PM,3:01 PM,N', $csv);
        $this->assertStringNotContainsString('1:45 PM,3:01 PM', $csv);

        $month = app(\App\Services\DssAttendance::class)->month(2026, 12, [], false, 'Liam');
        $this->assertSame('0 h', collect($month['rows'])->firstWhere('id', $this->liam->id)['hrs']);
    }

    public function test_a_single_visit_is_unchanged(): void
    {
        Attendance::first()->returns()->delete();

        $html = $this->actingAs($this->ray)->get(route('reports.index', ['report' => 'child', 'month' => '2026-12']))->getContent();
        $this->assertStringContainsString('<td class="tt">1h 16m</td>', $html);
        $this->assertStringNotContainsString('data-visits', $html);
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse('2026-12-14 '.$time, config('app.timezone'));
    }
}
