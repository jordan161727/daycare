<?php

namespace Tests\Feature;

use App\Models\StaffRule;
use App\Models\StaffScheduleWeek;
use App\Models\StaffShift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA round 5, B-27: the time-off confirmation invented a shift.
 *
 * "Out all day" on Thu Dec 17 for a teacher who was Off all week said
 * "Scheduled 7:30–8:30 AM in Infant". The draft week had no shift for
 * her, but StaffShift::live() leaves drafts out, so the page fell back
 * to what her rules would give her. Now the line reads only the real
 * Schedule, draft or published, says which, and says nothing for a week
 * with no schedule at all.
 */
class TimeOffUsesRealScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const MONDAY = '2026-12-14';

    private const THURSDAY = '2026-12-17';

    private User $admin;

    private User $tess;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00', config('app.timezone')));
        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Office Admin', 'must_change_password' => false]);
        $this->tess = User::factory()->create(['role' => 'teacher', 'name' => 'Teacher Tess', 'classroom' => 'Infant', 'employment' => 'PT', 'must_change_password' => false]);
        $this->other = User::factory()->create(['role' => 'teacher', 'name' => 'Other Teacher', 'classroom' => 'Toddler', 'employment' => 'FT', 'must_change_password' => false]);

        // Her rules would put her in from 7:30 — the window the old guess came from.
        StaffRule::create(['user_id' => $this->tess->id, 'rule_type' => 'AVAILABLE_WINDOW', 'priority' => 'HARD', 'day' => 'ALL', 'time_1' => '07:30', 'time_2' => '17:00']);
    }

    public function test_off_all_week_in_a_draft_says_not_on_the_draft_schedule(): void
    {
        $this->draftWeek();
        $this->shift($this->other, self::THURSDAY, 8 * 60, 16 * 60);   // the week has a roster; Tess is off

        $page = $this->offTab();
        $this->assertSame(['start' => null, 'end' => null, 'room' => null, 'schedule' => 'draft schedule'], $page['shifts'][self::THURSDAY]);

        $html = $this->save()->getContent();
        $this->assertStringContainsString('Not on the draft schedule that day — nothing to fix.', $html);
        $this->assertStringNotContainsString('Scheduled 7:30', $html);
        $this->assertStringNotContainsString('in Infant on Thu', $html);
    }

    public function test_a_draft_shift_is_used_and_called_a_draft(): void
    {
        $this->draftWeek();
        $this->shift($this->tess, self::THURSDAY, 9 * 60, 13 * 60);

        $this->assertSame(['start' => 540, 'end' => 780, 'room' => 'Infant', 'schedule' => 'draft schedule'], $this->offTab()['shifts'][self::THURSDAY]);
        $this->assertStringContainsString('Scheduled 9:00 AM–1:00 PM in Infant on Thu, Dec 17 (draft schedule).', $this->save()->getContent());
    }

    public function test_a_published_shift_is_called_published(): void
    {
        $this->draftWeek()->update(['published_at' => now()]);
        $this->shift($this->tess, self::THURSDAY, 9 * 60, 13 * 60);

        $this->assertStringContainsString('Scheduled 9:00 AM–1:00 PM in Infant on Thu, Dec 17 (published schedule).', $this->save()->getContent());
    }

    public function test_a_week_with_no_schedule_shows_no_line_at_all(): void
    {
        $page = $this->offTab();
        $this->assertNull($page['shifts'][self::THURSDAY]);

        $html = $this->save()->getContent();
        $this->assertStringNotContainsString('data-impact', $html);
        $this->assertStringNotContainsString('Scheduled 7:30', $html);
        // The form's own line is drawn only when there is something to say.
        $this->assertStringContainsString('<template x-if="preview">', $html);
        $this->assertStringContainsString('if (! s) return null;', $html);
    }

    private function draftWeek(): StaffScheduleWeek
    {
        return StaffScheduleWeek::create(['week_start' => self::MONDAY, 'generated_at' => now()]);
    }

    private function shift(User $who, string $date, int $start, int $end): StaffShift
    {
        return StaffShift::create([
            'week_start' => self::MONDAY, 'user_id' => $who->id, 'shift_date' => $date,
            'day' => strtoupper(Carbon::parse($date)->format('D')), 'starts_at' => $start, 'ends_at' => $end,
            'classroom' => $who->classroom, 'role' => StaffShift::ROLE_STAFF,
        ]);
    }

    /** The view data for the Time off tab. */
    private function offTab(): array
    {
        $response = $this->actingAs($this->admin)->get(route('staff.show', [$this->tess, 'tab' => 'off']))->assertOk();

        return $response->viewData('timeOff');
    }

    /** "Out all day" on the Thursday, then the tab it lands on. */
    private function save()
    {
        $this->actingAs($this->admin)
            ->post(route('staff.time-off.store', $this->tess), ['kind' => 'all', 'date' => self::THURSDAY, 'reason' => 'sick', 'paid' => '0'])
            ->assertSessionHasNoErrors();

        return $this->actingAs($this->admin)->get(route('staff.show', [$this->tess, 'tab' => 'off']))->assertOk();
    }
}
