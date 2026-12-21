<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * QA 15 Dec 2026, item 7: a save on another device reloaded the whole
 * Dashboard, closing whatever was open. Now only its figures are drawn again,
 * in place; pages that hold unsaved input say they are busy, so live sync
 * waits instead of reloading them.
 */
class DashboardSyncInPlaceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-14 10:00', config('app.timezone')));
        $this->admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
    }

    public function test_the_dashboard_marks_its_figures_to_swap_and_never_reloads_on_a_timer(): void
    {
        $html = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<div data-live-sync-swap="dashboard">\s*<div[^>]*data-dashboard-cards~', $html);
        $this->assertStringContainsString('data-ratios', explode('data-live-sync-swap="dashboard"', $html, 2)[1]);
        // Its own minute timer swaps too; a reload only if that fails and nobody is busy.
        $this->assertStringContainsString('window.liveSync.swap()', $html);
        $this->assertStringNotContainsString("setInterval(() => { if (navigator.onLine && ! document.hidden) location.reload(); }", $html);
        // The layout's live sync knows how to swap.
        $this->assertStringContainsString("querySelectorAll('[data-live-sync-swap]')", $html);
    }

    public function test_another_devices_save_redraws_the_figures_in_place_with_a_dialog_open(): void
    {
        $node = $this->node();

        if (! $node || ! is_file(base_path('node_modules/jsdom/package.json')) || ! is_file(base_path('node_modules/alpinejs/dist/cdn.js'))) {
            $this->markTestSkipped('node, jsdom and Alpine are needed to run live sync.');
        }

        $address = route('dashboard');
        $first = $this->actingAs($this->admin)->get($address)->assertOk()->getContent();

        // Another device adds a child.
        Child::create(['lan' => '4001', 'first_name' => 'Ava', 'last_name' => 'Cruz', 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01']);
        $fresh = $this->actingAs($this->admin)->get($address)->assertOk()->getContent();

        $one = tempnam(sys_get_temp_dir(), 'dash').'.html';
        $two = tempnam(sys_get_temp_dir(), 'dash').'.html';
        file_put_contents($one, $first);
        file_put_contents($two, $fresh);

        $process = new Process([$node, base_path('tests/js/dashboard-swap.cjs'), $one, $two, base_path('node_modules/alpinejs/dist/cdn.js'), $address], base_path(), ['NODE_PATH' => base_path('node_modules')]);
        $process->setTimeout(60)->run();
        @unlink($one);
        @unlink($two);

        $this->assertSame(0, $process->getExitCode(), "The sync script failed:\n".$process->getErrorOutput());
        $result = json_decode($process->getOutput(), true);
        $this->assertIsArray($result, 'No JSON: '.$process->getOutput());
        $this->assertSame([], $result['errors'], json_encode($result));

        $this->assertStringContainsString('of 0 enrolled', $result['before']);
        $this->assertStringContainsString('of 1 enrolled', $result['after'], 'the figures were drawn again');
        $this->assertTrue($result['fetchedPage']);
        $this->assertSame(0, $result['navigations'], 'nothing reloaded the page');
        $this->assertTrue($result['dialogStillOpen']);
        $this->assertFalse($result['bar'], 'caught up, so no "updated on another device" bar');
        $this->assertSame(999999, $result['version']);
    }

    public function test_pages_holding_unsaved_input_say_they_are_busy(): void
    {
        // Add child: busy while the form has unsaved changes (item 1).
        $this->actingAs($this->admin)->get(route('children.create'))->assertOk()
            ->assertSee(':data-live-sync-busy="dirty ? \'\' : null"', false);

        // The comment composer, DSS export options and the "who gets the app"
        // picker: busy while open.
        foreach (['components/attendance-comments', 'dss/index', 'parent-app/_row'] as $view) {
            $this->assertStringContainsString(':data-live-sync-busy="', file_get_contents(resource_path("views/{$view}.blade.php")), $view);
        }

        // Director Attendance's child card is a modal dialog, which live sync waits for.
        $this->assertMatchesRegularExpression('~role="dialog" aria-modal="true"[^>]*data-card-dialog~', file_get_contents(resource_path('views/attendance/index.blade.php')));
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
