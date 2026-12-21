<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Child;
use App\Models\DssDayMark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA round 5, B-30: DSS Undo did not bring the cell back.
 *
 * "Adkins, Declan, Wed Dec 9 → Absent → Undo still shows Abs." Two causes:
 *
 *  - a second Absent on a day already Absent went on the Undo stack as a
 *    change, so the first Undo put Absent back. The page now leaves out a
 *    cell already in the state asked for.
 *  - Undo sent back what the cell showed (first in, last out), not the
 *    day, so a day with trips out and back came back as one stretch and
 *    lost its hours. The save now returns DssAttendance::snapshot() of each
 *    day as it stood, and Undo puts exactly that back.
 *
 * Each reply carries the month, so the cell, the totals and the warnings
 * are redrawn from it.
 */
class DssUndoTest extends TestCase
{
    use RefreshDatabase;

    private User $ray;

    private Child $declan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:30:00', config('app.timezone')));
        config()->set('daycare.dss.users', 'ray@example.com');
        $this->ray = User::create(['name' => 'Ray K', 'email' => 'ray@example.com', 'password' => 'password', 'role' => 'admin']);

        $this->declan = Child::create([
            'lan' => '10077', 'first_name' => 'Declan', 'last_name' => 'TEST-Adkins', 'status' => 'Active', 'classroom' => 'School Age', 'classroom_override' => 'School Age',
            'dob' => '2018-06-01', 'dss_cin' => 'AA11111A', 'dss_case_no' => 'S1100999A', 'expected_hours_per_week' => 30,
            'drop_off_time' => '07:15', 'pick_up_time' => '18:00', 'schedule_days' => [1, 2, 3, 4, 5],
        ]);
    }

    public function test_absent_then_undo_brings_back_a_day_with_no_times(): void
    {
        $before = $this->cell('2026-12-09');
        $this->assertSame('open', $before['st']);

        $absent = $this->apply([['child_id' => $this->declan->id, 'date' => '2026-12-09', 'state' => ['st' => 'abs']]]);
        $this->assertSame('abs', $this->cellIn($absent, '2026-12-09')['st']);
        $this->assertCount(1, $absent['undo']);
        $this->assertSame('restore', $absent['undo'][0]['state']['st']);

        $undone = $this->apply($absent['undo']);
        $this->assertSame('open', $this->cellIn($undone, '2026-12-09')['st'], 'Undo left the cell Absent');
        $this->assertSame($before['lines'], $this->cellIn($undone, '2026-12-09')['lines']);
        $this->assertSame(0, DssDayMark::count());
    }

    public function test_undo_puts_a_day_with_trips_out_back_exactly_with_its_hours(): void
    {
        $tz = config('app.timezone');
        $am = Attendance::create(['child_id' => $this->declan->id, 'attendance_date' => '2026-12-09', 'session' => 'AM',
            'signed_in_at' => Carbon::parse('2026-12-09 07:20', $tz), 'signed_out_at' => Carbon::parse('2026-12-09 08:30', $tz)]);
        $pm = Attendance::create(['child_id' => $this->declan->id, 'attendance_date' => '2026-12-09', 'session' => 'PM',
            'signed_in_at' => Carbon::parse('2026-12-09 15:00', $tz), 'signed_out_at' => Carbon::parse('2026-12-09 17:30', $tz),
            'health_in_code' => 0, 'health_in_note' => 'Sniffly']);
        $pm->returns()->create(['left_at' => Carbon::parse('2026-12-09 15:30', $tz), 'returned_at' => Carbon::parse('2026-12-09 16:00', $tz), 'performed_by' => $this->ray->id]);

        $start = $this->row($this->grid());
        $startCell = $this->cell('2026-12-09');

        $absent = $this->apply([['child_id' => $this->declan->id, 'date' => '2026-12-09', 'state' => ['st' => 'abs']]]);
        $this->assertSame(0, Attendance::where('child_id', $this->declan->id)->count());
        $this->assertNotSame($start['hrs'], $this->row($absent)['hrs'], 'Absent took the hours off');

        $undone = $this->apply($absent['undo']);

        // The cell, the row's totals and its warnings are as they were.
        $this->assertSame($startCell['lines'], $this->cellIn($undone, '2026-12-09')['lines']);
        $this->assertSame($startCell['tip'], $this->cellIn($undone, '2026-12-09')['tip']);
        $after = $this->row($undone);
        foreach (['hrs', 'nDays', 'diff', 'noOutTxt'] as $key) {
            $this->assertSame($start[$key] ?? null, $after[$key] ?? null, $key.' after Undo');
        }

        // The rows themselves: both sessions, the trip out, the health note.
        $rows = Attendance::with('returns')->where('child_id', $this->declan->id)->orderBy('signed_in_at')->get();
        $this->assertSame(['AM', 'PM'], $rows->pluck('session')->all());
        $this->assertSame('17:30', $rows[1]->signed_out_at->timezone($tz)->format('H:i'));
        $this->assertSame('Sniffly', $rows[1]->health_in_note);
        $this->assertCount(1, $rows[1]->returns);
        $this->assertSame('15:30', $rows[1]->returns[0]->left_at->timezone($tz)->format('H:i'));
        $this->assertSame(0, DssDayMark::count());
    }

    public function test_undo_after_clear_puts_an_absent_mark_back(): void
    {
        $this->apply([['child_id' => $this->declan->id, 'date' => '2026-12-09', 'state' => ['st' => 'abs']]]);
        $cleared = $this->apply([['child_id' => $this->declan->id, 'date' => '2026-12-09', 'state' => ['st' => 'clear']]]);
        $this->assertSame('open', $this->cellIn($cleared, '2026-12-09')['st']);

        $undone = $this->apply($cleared['undo']);
        $this->assertSame('abs', $this->cellIn($undone, '2026-12-09')['st']);
    }

    public function test_the_page_leaves_out_a_change_that_changes_nothing_and_keeps_a_failed_undo(): void
    {
        $html = $this->actingAs($this->ray)->get(route('dss.index'))->assertOk()->getContent();

        $this->assertStringContainsString("if (label !== null) ops = ops.filter(o => ! this.unchanged(o));", $html);
        $this->assertStringContainsString("if (label !== null && undo.length) this.hist = [...this.hist, {ops: undo, label}].slice(-20);", $html);
        $this->assertStringContainsString("if (await this.send(h.ops, null)) this.hist = this.hist.filter(x => x !== h);", $html);
    }

    public function test_a_failed_change_writes_nothing(): void
    {
        $this->actingAs($this->ray)->postJson(route('dss.apply', ['month' => '2026-12']), ['ops' => [
            ['child_id' => $this->declan->id, 'date' => '2026-12-08', 'state' => ['st' => 'abs']],
            ['child_id' => $this->declan->id, 'date' => '2026-12-09', 'state' => ['st' => 'pres', 'segs' => [['in' => '5:00p', 'out' => '3:00p']]]],
        ]])->assertStatus(422);

        $this->assertSame(0, DssDayMark::count(), 'the first op was kept when the second failed');
    }

    private function apply(array $ops): array
    {
        return $this->actingAs($this->ray)->postJson(route('dss.apply', ['month' => '2026-12']), ['ops' => $ops])->assertOk()->json();
    }

    private function grid(): array
    {
        return $this->actingAs($this->ray)->getJson(route('dss.grid', ['month' => '2026-12']))->assertOk()->json();
    }

    private function row(array $grid): array
    {
        return collect($grid['rows'])->firstWhere('id', $this->declan->id);
    }

    private function cellIn(array $grid, string $date): array
    {
        return $this->row($grid)['cells'][$date];
    }

    private function cell(string $date): array
    {
        return $this->cellIn($this->grid(), $date);
    }
}
