<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA round 7, B-10: Ava Cruz has 45 h a week agreed against 28.5 h on her
 * days and times. The record now says so when the two are more than 5 h
 * apart. "Hours not agreed" (no days or no times) is unchanged.
 */
class HoursGapNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_gap_over_five_hours_is_noted_on_the_record_and_the_hours_rule_is_unchanged(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
        // Mon, Wed, Fri 7:30 AM – 5:00 PM = 28.5 h.
        $ava = Child::create(['lan' => '1003', 'first_name' => 'Ava', 'last_name' => 'Cruz', 'status' => 'Pending', 'schedule_days' => [1, 3, 5], 'drop_off_time' => '07:30', 'pick_up_time' => '17:00', 'expected_hours_per_week' => 45]);

        $this->assertSame(28.5, $ava->hoursPerWeek());
        $this->assertSame('Scheduled 28.5 h a week against 45 h agreed — 16.5 h less than agreed.', $ava->hoursGap());
        $this->assertTrue($ava->hoursAgreed(), 'still counts as agreed: the rule is the director’s call');

        $html = $this->actingAs($admin)->get(route('children.show', $ava))->assertOk()->getContent();
        $this->assertStringContainsString('data-hours-gap>⚠ Scheduled 28.5 h a week against 45 h agreed', $html);

        // Listed in Settings › Rooms & hours too.
        $settings = $this->actingAs($admin)->get(route('settings.rooms'))->assertOk()->getContent();
        $this->assertStringContainsString('data-hours-gap-child="1003"', $settings);
        $this->assertStringContainsString('Scheduled 28.5 h a week against 45 h agreed', $settings);

        // 2.5 h apart: noted. Within 2 h, or nothing agreed, or no schedule: no note.
        $ava->update(['expected_hours_per_week' => 31]);
        $this->assertNotNull($ava->fresh()->hoursGap());
        $ava->update(['expected_hours_per_week' => 30]);
        $this->assertNull($ava->fresh()->hoursGap());
        $this->assertStringNotContainsString('data-hours-gap-child="1003"', $this->actingAs($admin)->get(route('settings.rooms'))->getContent());
        $ava->update(['expected_hours_per_week' => null]);
        $this->assertNull($ava->fresh()->hoursGap());
        $this->assertNull(Child::create(['lan' => '1001', 'first_name' => 'Mia', 'last_name' => 'Alvarez', 'status' => 'Pending', 'expected_hours_per_week' => 45])->hoursGap());

        // Scheduled over agreed reads the other way.
        $liam = Child::create(['lan' => '1004', 'first_name' => 'Liam', 'last_name' => 'Diaz', 'status' => 'Pending', 'schedule_days' => [1, 2, 3, 4, 5], 'drop_off_time' => '08:00', 'pick_up_time' => '17:30', 'expected_hours_per_week' => 18]);
        $this->assertSame('Scheduled 47.5 h a week against 18 h agreed — 29.5 h more than agreed.', $liam->hoursGap());
    }
}
