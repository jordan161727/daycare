<?php

namespace Tests\Feature;

use App\Exports\StaffTimesheetExport;
use App\Models\TimePunch;
use App\Models\User;
use App\Services\TimeClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * QA round 6, B-32: the timesheet export collapsed a day to first in / last
 * out. Teacher Tess on Tue Dec 15 punched 5:25–5:27, 6:29–6:30 and
 * 6:41–6:41 PM and the row read "5:25 PM | 6:41 PM", a 76-minute shift.
 * Each day now lists its punches, and Hours adds up the sessions by the same
 * clock as the timecards and Reports > Staff attendance (TimeClock::day).
 */
class TimesheetExportHoursTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-17 10:00:00'));
        $this->director = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'can_view_pay' => true]);
    }

    public function test_a_day_of_separate_sessions_exports_their_sum_not_first_in_to_last_out(): void
    {
        $tess = User::factory()->create(['role' => 'teacher', 'name' => 'Teacher Tess', 'pay_rate' => null]);
        foreach ([['17:25', '17:27'], ['18:29', '18:30'], ['18:41', '18:41']] as [$in, $out]) {
            $this->punch($tess, '2026-12-15 '.$in, TimePunch::IN);
            $this->punch($tess, '2026-12-15 '.$out, TimePunch::OUT);
        }

        $sam = User::factory()->create(['role' => 'teacher', 'name' => 'Sam Split', 'pay_rate' => '19.00']);
        // Two sessions with a long gap: 7:00–11:00 and 2:00–5:00 = 7 h, not 10 —
        // less the half-hour the break rule takes off a day over six hours with
        // no lunch punched (PaidHours), as the timecard does: 6.50.
        $this->punch($sam, '2026-12-15 07:00', TimePunch::IN);
        $this->punch($sam, '2026-12-15 11:00', TimePunch::OUT);
        $this->punch($sam, '2026-12-15 14:00', TimePunch::IN);
        $this->punch($sam, '2026-12-15 17:00', TimePunch::OUT);

        $rows = $this->export(['from' => '2026-12-14', 'to' => '2026-12-18']);

        $t = $rows->firstWhere(1, 'Teacher Tess');
        $this->assertSame(['5:25 PM', '6:41 PM'], [$t[6], $t[7]]);
        $this->assertSame('5:25–5:27 PM, 6:29–6:30 PM, 6:41–6:41 PM', $t[8]);
        $this->assertSame('0.05', $t[9], 'three minutes, not seventy-six');
        $this->assertSame('Not set', $t[3], 'no pay rate on the record is said, not left blank');

        $s = $rows->firstWhere(1, 'Sam Split');
        $this->assertSame('7:00–11:00 AM, 2:00–5:00 PM', $s[8]);
        $this->assertSame('6.50', $s[9]);
        $this->assertSame('19.00', (string) $s[3]);
        $this->assertSame('6.50', $s[12]);

        // The same minutes as the timecard and the Staff attendance report.
        foreach ([[$tess, $t], [$sam, $s]] as [$who, $row]) {
            $worked = app(TimeClock::class)->day($who->id, '2026-12-15')['worked'];
            $this->assertSame(number_format($worked / 60, 2, '.', ''), $row[9]);
        }
    }

    public function test_a_missing_clock_out_is_flagged_at_zero_and_an_edit_is_marked(): void
    {
        $pat = User::factory()->create(['role' => 'teacher', 'name' => 'Pat Open']);
        $this->punch($pat, '2026-12-14 08:00', TimePunch::IN);
        $this->punch($pat, '2026-12-14 12:00', TimePunch::OUT);
        $this->punch($pat, '2026-12-14 13:00', TimePunch::IN);   // never out
        $this->punch($pat, '2026-12-15 08:00', TimePunch::IN);
        $this->punch($pat, '2026-12-15 16:00', TimePunch::OUT);

        // A clock-out put right by hand on Wednesday.
        $this->punch($pat, '2026-12-16 08:00', TimePunch::IN);
        $this->actingAs($this->director)->postJson(route('timesheets.panel', ['user' => $pat, 'date' => '2026-12-16']), [
            'reason' => 'forgot_out', 'changes' => [['op' => 'add', 'type' => TimePunch::OUT, 'at' => '15:00']],
        ])->assertOk();

        $rows = $this->export(['from' => '2026-12-14', 'to' => '2026-12-16'])->where(1, 'Pat Open')->values();

        $this->assertSame(['No clock-out', '0.00', '', '8:00 AM–12:00 PM, 1:00 PM–no out'], [$rows[0][10], $rows[0][9], $rows[0][7], $rows[0][8]]);
        $this->assertSame('7.50', $rows[1][9], '8 h less the break rule’s half hour');
        $this->assertSame(['Edited', '6.50', 'Edited'], [$rows[2][10], $rows[2][9], $rows[2][11]]);
        $this->assertSame('14.00', $rows[0][12], 'the total is the Hours column added up');
    }

    private function punch(User $staff, string $at, string $type): void
    {
        app(TimeClock::class)->punch($staff, $type, Carbon::parse($at));
    }

    private function export(array $query)
    {
        Excel::fake();
        $this->actingAs($this->director)->get(route('staff.timesheets.export', $query))->assertOk();

        $rows = collect();
        Excel::assertDownloaded('timesheet-'.$query['from'].'-to-'.$query['to'].'.xlsx', function (StaffTimesheetExport $export) use (&$rows) {
            $rows = $export->collection();

            return true;
        });

        return $rows;
    }
}
