<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA round 5, B-25: the age warning was missing on Director Attendance.
 *
 * "2y 9m — PreK is for 3–under 4 yrs; by age, Toddler (room set by hand)"
 * reached the page, but only the sheet's room cell drew the ⚠. A phone
 * draws the register as cards, and Avatar mode is cards on any screen;
 * both printed the room name alone. Every layout now draws the same mark
 * from the same roomMark(child).
 */
class RegisterAgeWarningTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_child_set_by_hand_outside_their_age_band_is_warned_in_every_layout(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 09:00:00', config('app.timezone')));
        $admin = User::factory()->create(['role' => 'admin']);

        $child = Child::create([
            'lan' => '8801',
            'first_name' => 'Quinn',
            'last_name' => 'TEST-Agefit',
            'status' => 'Active',
            'classroom' => 'Toddler',
            'dob' => '2024-03-01',   // 2y 9m on the day
            'drop_off_time' => '08:00',
            'schedule_days' => [1, 2, 3, 4, 5],
        ]);
        $child->forceFill(['classroom_override' => 'PreK', 'classroom_override_from' => '2026-12-14'])->save();
        $this->assertSame('PreK', $child->fresh()->classroom);

        $html = $this->actingAs($admin)->get(route('attendance.index'))->assertOk()->getContent();

        // The data: this child's row says mismatch, with the words.
        // @js() writes quotes and dashes as \u escapes.
        $u = '\\'.'u';
        $this->assertStringContainsString("room_fit{$u}0022:{$u}0022mismatch", $html);
        // The text is JSON inside JSON, so its dashes are escaped twice.
        $uu = '\\\\'.'u';
        $this->assertStringContainsString("2y 9m {$uu}2014 PreK is for 3{$uu}2013under 4 yrs; by age, Toddler (room set by hand).", $html);

        // The marks: Avatar cards, then the sheet, then the phone cards.
        $avatar = strpos($html, 'x-if="mode === \'avatar\'"');
        $sheet = strpos($html, 'class="att-th att-meta att-w-room"');
        $phone = strpos($html, 'x-if="isPhone && mode === \'sheet\'"');
        $this->assertNotFalse($avatar);
        $this->assertNotFalse($sheet);
        $this->assertNotFalse($phone);
        $this->assertTrue($avatar < $sheet && $sheet < $phone, 'layouts in the expected order');

        $mark = 'x-text="roomMark(child)"';
        $this->assertStringContainsString($mark, substr($html, $avatar, $sheet - $avatar), 'Avatar cards draw the ⚠');
        $this->assertStringContainsString($mark, substr($html, $sheet, $phone - $sheet), 'the sheet draws the ⚠');
        $this->assertStringContainsString($mark, substr($html, $phone, 20000), 'phone cards draw the ⚠');
        $this->assertSame(3, substr_count($html, 'data-room-mark'));

        // A card's spoken name carries the warning too.
        $this->assertStringContainsString("(child.room_fit === 'mismatch' && child.room_fit_text ? ' (' + child.room_fit_text + ')' : '')", $html);
    }
}
