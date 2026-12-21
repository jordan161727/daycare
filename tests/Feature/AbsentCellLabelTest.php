<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\DssDayMark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA round 5, B-28: on Director Attendance an Absent cell was read out as
 * "not attending". cellLabel() had no Absent branch, so an Absent day fell
 * through to the scheduled / not-scheduled words. Now Absent is "absent",
 * and "not attending" is the dot alone. The hover says the same.
 *
 * Checked in Chrome as well: "Ada Fitcheck Monday, Dec 14: absent" on the
 * Absent day and "…Tuesday, Dec 15: not attending" on the dot.
 */
class AbsentCellLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_absent_cell_is_labelled_absent_and_only_the_dot_is_not_attending(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 09:00:00', config('app.timezone')));
        $admin = User::factory()->create(['role' => 'admin']);

        $child = Child::create([
            'lan' => '8802', 'first_name' => 'Ada', 'last_name' => 'TEST-Absent', 'status' => 'Active',
            'classroom' => 'Toddler', 'dob' => '2024-06-01', 'drop_off_time' => '08:00', 'schedule_days' => [1, 2, 3, 4, 5],
        ]);
        DssDayMark::create(['child_id' => $child->id, 'marked_on' => '2026-12-14', 'mark' => DssDayMark::ABSENT, 'created_by' => $admin->id]);
        DssDayMark::create(['child_id' => $child->id, 'marked_on' => '2026-12-15', 'mark' => DssDayMark::NONE, 'created_by' => $admin->id]);

        $html = $this->actingAs($admin)->get(route('attendance.index'))->assertOk()->getContent();

        // The marks reach the page: Monday Absent, Tuesday a dot.
        $q = '\\'.'u0022';
        $this->assertStringContainsString("{$q}2026-12-14{$q}:{$q}absent{$q}", $html);
        $this->assertStringContainsString("{$q}2026-12-15{$q}:{$q}none{$q}", $html);

        // The label reads the mark before anything else but a time or a closure.
        $label = substr($html, strpos($html, 'cellLabel(child, date, session) {'), 1600);
        $this->assertStringContainsString("const mark = this.dayMark(child.id, date);", $label);
        $this->assertStringContainsString("(mark === 'absent' ? 'absent'", $label);
        $this->assertStringContainsString("(mark === 'none' ? 'not attending'", $label);
        $this->assertLessThan(strpos($label, "? 'expected' : 'not attending'"), strpos($label, "(mark === 'absent' ? 'absent'"));

        // The hover agrees.
        $this->assertStringContainsString("'Absent. Tap: back to the times it had, or to expected.' : 'Absent.'", $html);
        $this->assertStringContainsString("'Not attending. Tap: Absent.' : 'Not attending.'", $html);
    }
}
