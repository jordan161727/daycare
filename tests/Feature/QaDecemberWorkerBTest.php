<?php

namespace Tests\Feature;

use App\Models\CalendarEvent;
use App\Models\TimePunch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA, 22 Dec 2026:
 *  2b  History → a day opens "Correct a day" in view and focused.
 *   9  An out-time before the in-time says "Check the times", not "Cannot sign in".
 *  10  Editing a calendar entry says why Closed is not offered.
 *      Delete asks first, inside the dialog, not with the browser's confirm().
 *  12  The Week column counts a shift still running today, and says so.
 *  13  Children / Family app / DSS each say what their number counts.
 */
class QaDecemberWorkerBTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $tess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-14 12:00', config('app.timezone')));
        $this->admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
        $this->tess = User::factory()->create(['name' => 'Tess Ortiz', 'role' => 'teacher', 'must_change_password' => false]);
    }

    private function punch(string $at, string $type): void
    {
        TimePunch::create(['user_id' => $this->tess->id, 'work_date' => substr($at, 0, 10), 'punched_at' => Carbon::parse($at, config('app.timezone')), 'type' => $type, 'source' => 'kiosk']);
    }

    public function test_the_week_column_counts_a_shift_still_running_and_says_so(): void
    {
        $this->punch('2026-12-14 09:00', TimePunch::IN);

        $html = $this->actingAs($this->admin)->get(route('staff.timesheets'))->assertOk()->getContent();
        $this->assertStringContainsString('display: block; font-size: 11px; font-weight: 500;" data-hours-live', $html);
        $this->assertMatchesRegularExpression('/data-hours-total[^>]*>\s*3h 00m/', $html);

        $panel = $this->actingAs($this->admin)->getJson(route('timesheets.panel', ['user' => $this->tess, 'date' => '2026-12-14']))->assertOk();
        $panel->assertJsonPath('hours_label', '3h 00m')->assertJsonPath('hours_live', true);
    }

    public function test_a_finished_shift_is_not_marked_in_progress(): void
    {
        $this->punch('2026-12-14 07:00', TimePunch::IN);
        $this->punch('2026-12-14 11:00', TimePunch::OUT);

        $html = $this->actingAs($this->admin)->get(route('staff.timesheets'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-hours-total[^>]*>\s*4h 00m/', $html);
        $this->assertStringContainsString('display: none; font-size: 11px; font-weight: 500;" data-hours-live', $html);
        $this->actingAs($this->admin)->getJson(route('timesheets.panel', ['user' => $this->tess, 'date' => '2026-12-14']))->assertJsonPath('hours_live', false);
    }

    public function test_opening_a_day_scrolls_the_correct_panel_into_view_and_focuses_it(): void
    {
        $html = $this->actingAs($this->admin)->get(route('staff.timesheets'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-correct-panel[^>]*tabindex="-1"|tabindex="-1"[^>]*data-correct-panel/', $html);
        $this->assertStringContainsString('scrollIntoView', $html);
        $this->assertStringContainsString('preventScroll', $html);
    }

    public function test_a_bad_time_on_director_attendance_says_check_the_times(): void
    {
        $html = $this->actingAs($this->admin)->get(route('attendance.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-notice-title', $html);
        $this->assertStringContainsString("noticeTitle = 'Check the times'", $html);
        $this->assertStringContainsString("noticeTitle || 'Cannot sign in'", $html);
    }

    public function test_the_calendar_edit_explains_closed_and_delete_asks_in_the_dialog(): void
    {
        CalendarEvent::create(['kind' => 'event', 'title' => 'Picture day', 'starts_on' => '2026-12-16']);

        $html = $this->actingAs($this->admin)->get(route('calendar.index', ['month' => '2026-12']))->assertOk()->getContent();
        $this->assertStringContainsString('data-closed-hint', $html);
        $this->assertStringContainsString('delete this entry and add the day again as <b>Closed</b>', $html);
        $this->assertStringContainsString('data-delete-confirm', $html);
        $this->assertStringContainsString('data-delete-yes', $html);
        $this->assertStringNotContainsString("confirm('Take", $html);
    }

    public function test_each_count_says_what_it_counts(): void
    {
        $this->actingAs($this->admin)->get(route('children.index'))->assertOk()
            ->assertSee('data-count-note', false)->assertSee('A child entered twice counts twice.');
        $this->actingAs($this->admin)->get(route('parent-app.index'))->assertOk()
            ->assertSee('data-count-note', false)->assertSee('Duplicate records merged');

        config()->set('daycare.dss.users', 'ray@example.com');
        $ray = User::create(['name' => 'Ray K', 'email' => 'ray@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->actingAs($ray)->get(route('dss.index'))->assertOk()
            ->assertSee('data-count-note', false)->assertSee('anyone who left during it included');
    }
}
