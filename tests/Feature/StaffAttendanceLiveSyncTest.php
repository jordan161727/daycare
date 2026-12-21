<?php

namespace Tests\Feature;

use App\Models\TimePunch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * QA, 15 Dec 2026: /staff-timesheets said "Live" but a clock-in on the front
 * desk did not show until somebody reloaded — and a reload only happened when
 * nobody had touched the page for a few seconds, losing the view and filter.
 * Its live cards, live list and History grid now redraw in place on any save
 * (clock-in, clock-out, break, room change), the way the Dashboard does.
 */
class StaffAttendanceLiveSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $tess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-14 10:00', config('app.timezone')));
        $this->admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
        $this->tess = User::factory()->create(['name' => 'Tess Ortiz', 'role' => 'teacher', 'must_change_password' => false]);
    }

    public function test_the_live_cards_live_list_and_grid_are_marked_to_redraw_in_place(): void
    {
        $html = $this->actingAs($this->admin)->get(route('staff.timesheets'))->assertOk()->getContent();

        $this->assertStringContainsString('data-live-cards data-live-sync-swap="staff-cards"', $html);
        $this->assertStringContainsString('data-live-sync-swap="staff-live"', $html);
        $this->assertStringContainsString('data-live-sync-swap="staff-grid"', $html);
        // The editing panel is outside every swapped part: an open correction is never redrawn.
        $panel = strpos($html, 'data-correct-panel');
        $grid = strpos($html, 'data-live-sync-swap="staff-grid"');
        $this->assertNotFalse($panel);
        $this->assertGreaterThan($grid, $panel);
        $this->assertStringNotContainsString('data-correct-panel', substr($html, $grid, $panel - $grid - 200));
    }

    public function test_clock_punches_tell_every_open_screen_to_catch_up(): void
    {
        foreach (['clock.kiosk.punch', 'clock.punch', 'room.kiosk.punch', 'kiosk.punch', 'timesheets.panel.save', 'timesheets.day.punch', 'timesheets.punch.amend'] as $name) {
            $this->assertFalse(\Illuminate\Support\Str::is([
                'login', 'login.*', 'logout', 'password.*', 'profile.*', 'messages.*', 'sms.*',
                'kiosk.unlock', 'kiosk.lock', '*.identify', 'room.kiosk.setup*', 'live-sync.*',
            ], $name), "$name would not bump live sync");
            $this->assertContains('web', app('router')->getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
    }

    public function test_a_clock_in_elsewhere_redraws_the_live_list_without_a_reload(): void
    {
        $node = $this->node();

        if (! $node || ! is_file(base_path('node_modules/jsdom/package.json')) || ! is_file(base_path('node_modules/alpinejs/dist/cdn.js'))) {
            $this->markTestSkipped('node, jsdom and Alpine are needed to run live sync.');
        }

        $address = route('staff.timesheets');
        $first = $this->actingAs($this->admin)->get($address)->assertOk()->getContent();

        // The front-desk clock, on another device.
        TimePunch::create(['user_id' => $this->tess->id, 'work_date' => '2026-12-14', 'punched_at' => Carbon::parse('2026-12-14 09:58', config('app.timezone')), 'type' => TimePunch::IN, 'source' => 'kiosk']);
        $fresh = $this->actingAs($this->admin)->get($address)->assertOk()->getContent();

        $one = tempnam(sys_get_temp_dir(), 'ts').'.html';
        $two = tempnam(sys_get_temp_dir(), 'ts').'.html';
        file_put_contents($one, $first);
        file_put_contents($two, $fresh);

        $process = new Process([$node, base_path('tests/js/timesheet-swap.cjs'), $one, $two, base_path('node_modules/alpinejs/dist/cdn.js'), $address], base_path(), ['NODE_PATH' => base_path('node_modules')]);
        $process->setTimeout(60)->run();
        @unlink($one);
        @unlink($two);

        $this->assertSame(0, $process->getExitCode(), "The sync script failed:\n".$process->getErrorOutput());
        $result = json_decode($process->getOutput(), true);
        $this->assertIsArray($result, 'No JSON: '.$process->getOutput());
        $this->assertSame([], $result['errors'], json_encode($result));

        $this->assertStringContainsString('Clocked in now0', $result['before']['cards']);
        $this->assertStringContainsString('Clocked in now1', $result['after']['cards'], json_encode($result));
        $this->assertStringContainsString('9:58', $result['after']['row'], 'the clock-in time is on the row');
        $this->assertTrue($result['after']['grid']);
        $this->assertTrue($result['fetchedPage']);
        $this->assertSame(0, $result['navigations'], 'nothing reloaded the page');
        $this->assertTrue($result['dialogStillOpen']);
        $this->assertTrue($result['liveShown'], 'the Live view is still the one on screen');
        $this->assertFalse($result['bar']);
        $this->assertSame(999999, $result['version']);

        // Only what is on screen is asked for; the hidden History grid waits (QA, 16 Dec 2026).
        $this->assertSame(['staff-cards,staff-live'], $result['partsAsked']);
        $this->assertTrue($result['gridStale']);
        $this->assertSame(['staff-grid'], $result['partsAfterHistory']);
        $this->assertFalse($result['gridStaleAfter']);
    }

    public function test_a_live_only_refresh_skips_building_the_history_grid(): void
    {
        TimePunch::create(['user_id' => $this->tess->id, 'work_date' => '2026-12-14', 'punched_at' => Carbon::parse('2026-12-14 09:58', config('app.timezone')), 'type' => TimePunch::IN, 'source' => 'kiosk']);

        $full = $this->actingAs($this->admin)->get(route('staff.timesheets'))->getContent();
        $live = $this->actingAs($this->admin)->withHeaders(['X-Live-Sync-Parts' => 'staff-cards,staff-live'])->get(route('staff.timesheets'))->getContent();

        $cards = fn ($html) => preg_match('~data-live-sync-swap="staff-cards">(.*?)</section>~s', $html, $m) ? $m[1] : null;
        $list = fn ($html) => preg_match('~data-live-sync-swap="staff-live">(.*?)</section>~s', $html, $m) ? $m[1] : null;
        $this->assertNotNull($cards($live));
        $this->assertSame($cards($full), $cards($live), 'the same live figures');
        $this->assertSame($list($full), $list($live), 'the same live list');
        $this->assertStringContainsString('data-week-row=', $full);
        $this->assertStringNotContainsString('data-week-row=', $live, 'no History rows built');
    }

    private function node(): ?string
    {
        foreach (['node', 'node.exe'] as $candidate) {
            $which = new Process(PHP_OS_FAMILY === 'Windows' ? ['where', $candidate] : ['which', $candidate]);
            $which->run();

            if ($which->getExitCode() === 0) {
                return trim(strtok($which->getOutput(), "\r\n")) ?: $candidate;
            }
        }

        return null;
    }
}
