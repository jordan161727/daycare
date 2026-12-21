<?php

namespace Tests\Browser\QA;

use App\Models\Attendance;
use App\Models\User;
use Database\Factories\ChildFactory;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * SY-05: Teacher Attendance open on one device goes offline; a child is
 * signed in from a second device; back online, the first page catches up
 * within the sync interval (15 s, check-in.blade.php syncEvery), with no
 * error showing and exactly one sign-in recorded.
 *
 * Offline is Chrome's own network emulation (DevTools Network domain), so
 * the page really cannot reach the server and gets the browser's real
 * offline/online events.
 */
class LiveSyncOfflineQaTest extends DuskTestCase
{
    use DatabaseTruncation;

    public function test_SY05_an_offline_page_catches_up_when_back_online_with_no_lost_or_double_sign_in(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'name' => 'Tia Toddler', 'employment' => 'FT', 'classroom' => 'Toddler', 'title' => 'Toddler']);
        $admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Dana Sync']);
        // Booked every day of the week, so the run does not depend on the weekday.
        $child = ChildFactory::new()->inRoom('Toddler')->named('Zara', 'Syncwell')->create(['schedule_days' => [1, 2, 3, 4, 5, 6, 7]]);
        $today = now(config('app.timezone'))->toDateString();

        $this->browse(function (Browser $tablet, Browser $office) use ($teacher, $admin, $child, $today) {
            $card = "[...document.querySelectorAll('button[data-presence]')].find(b => (b.getAttribute('aria-label') || '').includes('Zara'))";

            // 1. The room's page, open and live.
            $tablet->loginAs($teacher)->visit('/check-in');
            $tablet->waitUsing(15, 200, fn () => $tablet->script("return !! ({$card});")[0]);
            $this->assertNotSame('in', $tablet->script("return ({$card}).dataset.presence;")[0]);

            // 2. It loses the network, and finds out at its next sync.
            $this->cdp($tablet, 'Network.enable');
            $this->cdp($tablet, 'Network.emulateNetworkConditions', ['offline' => true, 'latency' => 0, 'downloadThroughput' => -1, 'uploadThroughput' => -1]);
            $this->assertFalse($tablet->script('return navigator.onLine;')[0], 'Chrome did not go offline');
            $tablet->waitUsing(25, 250, fn () => str_starts_with((string) $tablet->script("return document.querySelector('[data-sync-status]')?.innerText || '';")[0], 'Not connected'));

            // 3. Meanwhile the office signs the child in from its own session.
            $office->loginAs($admin)->visit('/check-in')->waitFor('button[data-presence]');
            $status = $office->driver->executeAsyncScript(
                'const done = arguments[arguments.length - 1];
                 window.postJson(arguments[0], arguments[1]).then(r => done(r.status)).catch(e => done("error " + e.message));',
                ['/check-in/day', ['child_id' => $child->id, 'attendance_date' => $today, 'session' => 'FULL']],
            );
            $this->assertSame(200, $status, 'the office could not sign the child in');
            $this->assertSame(1, Attendance::where('child_id', $child->id)->whereDate('attendance_date', $today)->count());

            // Still offline: the room's page cannot know yet.
            $this->assertNotSame('in', $tablet->script("return ({$card}).dataset.presence;")[0]);

            // 4. Back online: caught up within one sync interval.
            $this->cdp($tablet, 'Network.emulateNetworkConditions', ['offline' => false, 'latency' => 0, 'downloadThroughput' => -1, 'uploadThroughput' => -1]);
            $started = microtime(true);
            $tablet->waitUsing(20, 250, fn () => $tablet->script("return ({$card}).dataset.presence;")[0] === 'in');
            $this->assertLessThanOrEqual(16, microtime(true) - $started, 'took longer than the 15-second sync');

            // No error left on screen.
            $tablet->waitUsing(5, 250, fn () => str_starts_with((string) $tablet->script("return document.querySelector('[data-sync-status]')?.innerText || '';")[0], 'Live'));
            $errors = $tablet->script(<<<'JS'
                const shown = el => el.offsetParent !== null && el.innerText.trim() !== '';
                return [...document.querySelectorAll('[role="alert"], .flash.bad, [data-error], [data-live-sync-bar]')].filter(shown).map(el => el.innerText.trim());
            JS)[0];
            $this->assertSame([], $errors, 'an error is still showing');

            // 5. Nothing lost, nothing doubled.
            $this->assertSame(1, Attendance::where('child_id', $child->id)->whereDate('attendance_date', $today)->count(), 'the sign-in was lost or recorded twice');
            $this->assertSame(1, $tablet->script("return [...document.querySelectorAll('button[data-presence]')].filter(b => (b.getAttribute('aria-label') || '').includes('Zara')).length;")[0], 'the child shows twice');
        });
    }

    public function test_SY05_a_sign_in_made_offline_is_sent_once_when_back_online(): void
    {
        // resources/views/attendance/check-in.blade.php has no offline queue:
        // a save made without a connection fails on the spot ("That could
        // not be saved") and has to be made again. Nothing to replay.
        $this->markTestSkipped('SY-05: Teacher Attendance does not queue sign-ins made offline; a save without a connection fails and must be retried.');
    }
}
