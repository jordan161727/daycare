<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\CentreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA round 7, B-09: Toddler (24–under 36 mo) was saved at 1:6 where New
 * York's table gives 1:5. The ratio is the director's setting and is not
 * changed; Settings > Rooms & hours now marks any room whose ratio is looser
 * than New York's for its ages (config daycare.ny_ratio, to be confirmed
 * with OCFS).
 */
class RoomRatioWarningTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_ratio_looser_than_new_york_is_marked_and_a_stricter_one_is_not(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'must_change_password' => false]);
        Setting::put('rooms.Toddler.ratio', 6);
        Setting::put('rooms.Infant.ratio', 4);
        Setting::put('rooms.Transition.ratio', 3);

        $settings = app(CentreSettings::class);
        $this->assertSame(5, $settings->nyRatio('Toddler'));
        $this->assertSame("Looser than New York's 1:5 for these ages", $settings->ratioWarning('Toddler'));
        $this->assertNull($settings->ratioWarning('Infant'), 'equal to New York is fine');
        $this->assertNull($settings->ratioWarning('Transition'), 'stricter is fine');

        $html = $this->actingAs($admin)->get(route('settings.rooms'))->assertOk()->getContent();
        $this->assertStringContainsString('data-ratio-warning="Toddler">⚠ Looser than New York&#039;s 1:5 for these ages', $html);
        $this->assertStringNotContainsString('data-ratio-warning="Infant"', $html);
        $this->assertStringNotContainsString('data-ratio-warning="Transition"', $html);

        // Only a warning: the saved ratio is left as it is.
        $this->assertSame(6, $settings->ratio('Toddler'));
    }

    public function test_the_dashboard_tiles_and_the_floor_plan_say_it_too(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'must_change_password' => false]);
        Setting::put('rooms.Toddler.ratio', 6);
        Setting::put('rooms.Infant.ratio', 4);

        $dashboard = $this->actingAs($admin)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-ratio-warning="Toddler">⚠ Ratio 1:6 — Looser than New York&#039;s 1:5 for these ages', $dashboard);
        $this->assertStringNotContainsString('data-ratio-warning="Infant"', $dashboard);

        $plan = $this->actingAs($admin)->get(route('floor-plan.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-ratio-warning="Toddler">⚠ looser than NY', $plan);
        $this->assertStringNotContainsString('data-ratio-warning="Infant"', $plan);
        // The room panel reads the same words from the room's data.
        $this->assertStringContainsString('data-room-ratio-warning', $plan);
        $this->assertMatchesRegularExpression('/ratioWarning[^,]{0,40}Looser than New York.{1,12}s 1:5 for these ages/', $plan);
    }
}
