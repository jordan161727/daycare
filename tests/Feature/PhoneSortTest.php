<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use App\Services\WeekSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * QA 15 Dec 2026, item 9: on a phone, Director Attendance draws one card per
 * child and the table's LAN and Student headers go — and with them any way
 * to sort by name. The card list has its own LAN and Name buttons now.
 */
class PhoneSortTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_phone_layout_has_lan_and_name_sort_buttons(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
        Child::create(['lan' => '5001', 'status' => 'Active', 'first_name' => 'Zoe', 'last_name' => 'Young', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'birth_date' => '2024-03-01']);
        $html = $this->actingAs($admin)->get(route('attendance.index'))->assertOk()->getContent();

        $phone = explode('x-if="isPhone ', $html, 2)[1] ?? '';
        $this->assertNotSame('', $phone, 'the phone layout is on the page');
        $this->assertStringContainsString('data-phone-sort', $phone);
        $this->assertStringContainsString("@click=\"toggleSort('lan')\" data-sort=\"lan\"", $phone);
        $this->assertStringContainsString("@click=\"toggleSort('name')\" data-sort=\"name\"", $phone);
    }

    public function test_pressing_name_and_lan_on_a_phone_reorders_the_cards(): void
    {
        $node = $this->node();

        if (! $node || ! is_file(base_path('node_modules/jsdom/package.json')) || ! is_file(base_path('node_modules/alpinejs/dist/cdn.js'))) {
            $this->markTestSkipped('node, jsdom and Alpine are needed to press the buttons.');
        }

        $this->travelTo(Carbon::parse('2026-12-14 09:00', config('app.timezone')));
        $admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);

        // LAN order and name order disagree.
        foreach ([['5001', 'Zoe', 'Young'], ['5002', 'Adam', 'Brown'], ['5003', 'Mia', 'Lopez']] as [$lan, $first, $last]) {
            Child::create(['lan' => $lan, 'status' => 'Active', 'first_name' => $first, 'last_name' => $last, 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'birth_date' => '2024-03-01', 'schedule_days' => [1, 2, 3, 4, 5]]);
        }
        app(WeekSchedule::class)->open('2026-12-14');

        $html = $this->actingAs($admin)->get(route('attendance.index'))->assertOk()->getContent();
        $page = tempnam(sys_get_temp_dir(), 'phonesort').'.html';
        file_put_contents($page, $html);

        $process = new Process([$node, base_path('tests/js/phone-sort.cjs'), $page, base_path('node_modules/alpinejs/dist/cdn.js')], base_path(), ['NODE_PATH' => base_path('node_modules')]);
        $process->setTimeout(60)->run();
        @unlink($page);

        $this->assertSame(0, $process->getExitCode(), "The script failed:\n".$process->getErrorOutput());
        $r = json_decode($process->getOutput(), true);
        $this->assertIsArray($r, 'No JSON: '.$process->getOutput());
        $this->assertSame([], $r['errors'], json_encode($r));

        $lans = fn (array $rows) => array_map(fn ($row) => substr($row, strrpos($row, '#') + 1), $rows);

        $this->assertSame(['lan', 'name'], $r['buttons']);
        $this->assertSame(['5001', '5002', '5003'], $lans($r['atFirst']));
        $this->assertSame(['lan:true', 'name:false'], $r['pressedAtFirst']);
        // Surname order: Brown, Lopez, Young.
        $this->assertSame(['5002', '5003', '5001'], $lans($r['byName']));
        $this->assertSame(['lan:false', 'name:true'], $r['pressedByName']);
        $this->assertSame(['5001', '5003', '5002'], $lans($r['byNameReversed']));
        $this->assertSame(['5001', '5002', '5003'], $lans($r['byLan']));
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
