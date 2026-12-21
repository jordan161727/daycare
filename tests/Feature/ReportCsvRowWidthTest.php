<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Child;
use App\Models\DssDayMark;
use App\Models\User;
use App\Services\Reports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA round 5, B-24: in /reports/export the Absent and "No sign-ins - check"
 * rows had 8 cells under the 9-column header (Room, Last name, First name,
 * Date, Status, In, Out, Hours, Visits). Every row is 9 now, and the CSV
 * writer pads any row to the header's width so no report can fall short.
 */
class ReportCsvRowWidthTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_row_of_the_child_attendance_csv_has_nine_columns(): void
    {
        $tz = config('app.timezone');
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00', $tz));
        $admin = User::factory()->create(['role' => 'admin']);

        $child = Child::create([
            'lan' => '8803', 'first_name' => 'Cole', 'last_name' => 'TEST-Width', 'status' => 'Active', 'classroom' => 'Toddler',
            'dob' => '2024-06-01', 'drop_off_time' => '08:00', 'pick_up_time' => '17:00', 'schedule_days' => [1, 2, 3, 4, 5],
            'enrollment_date' => '2026-11-01',
        ]);
        // Present Tue 8th, marked Absent Mon 14th; the 1st–7th had nobody signed in: "check".
        Attendance::create(['child_id' => $child->id, 'attendance_date' => '2026-12-08', 'session' => 'FULL',
            'signed_in_at' => Carbon::parse('2026-12-08 08:00', $tz), 'signed_out_at' => Carbon::parse('2026-12-08 16:00', $tz)]);
        DssDayMark::create(['child_id' => $child->id, 'marked_on' => '2026-12-14', 'mark' => DssDayMark::ABSENT, 'created_by' => $admin->id]);

        $csv = $this->actingAs($admin)->get(route('reports.export', ['report' => 'child', 'month' => '2026-12']))->assertOk()->getContent();
        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", $csv), fn ($line) => $line !== '')));

        $this->assertSame(['Room', 'Last name', 'First name', 'Date', 'Status', 'In', 'Out', 'Hours', 'Visits'], $rows[0]);
        $statuses = array_column(array_slice($rows, 1), 4);
        $this->assertContains('Present', $statuses);
        $this->assertContains('Absent', $statuses);
        $this->assertContains('No sign-ins - check', $statuses);

        foreach ($rows as $n => $row) {
            $this->assertCount(9, $row, 'row '.$n.': '.implode(',', $row));
        }
    }

    public function test_the_writer_pads_a_short_row_to_the_header(): void
    {
        $this->assertSame("A,B,C\n1,,\n", Reports::csv([['A', 'B', 'C'], ['1']]));
    }
}
