<?php

namespace Tests\Browser\QA;

use App\Models\RoomTabletCode;
use App\Models\StaffDevice;
use App\Models\User;
use Database\Factories\ChildFactory;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DuskTestCase;

/**
 * PH-05 and BR-06: phones and iPads, emulated in Chrome (viewport, pixel
 * ratio, touch, user agent) — a stand-in until the real devices are checked.
 * Chrome's engine is not Safari's, so a pass here does not clear iOS.
 */
class DevicesQaTest extends DuskTestCase
{
    use DatabaseTruncation;

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private const PIXEL = 'Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/150.0.0.0 Mobile Safari/537.36';

    private const IPAD = 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    /** The pages PH-05 lists, by path. */
    private const PHONE_PAGES = [
        'Dashboard' => '/dashboard',
        'Director Attendance' => '/attendance',
        'Teacher Attendance' => '/check-in',
        'Children' => '/children',
        'Floor plan' => '/floor-plan',
        'Schedule' => '/staff-schedule',
        'DSS' => '/dss',
        'Chores' => '/chores',
        'Messages' => '/messages',
        // /time-clock is switched off in this version (daycare.timesheet.clock.enabled);
        // the clock staff use is the front-desk one.
        'Clock' => '/clock',
    ];

    public static function phones(): array
    {
        return [
            'iPhone 14 (390x844)' => [390, 844, 3.0, self::IPHONE],
            'Pixel 7 (412x915)' => [412, 915, 2.625, self::PIXEL],
        ];
    }

    #[DataProvider('phones')]
    public function test_PH05_no_page_scrolls_sideways_and_the_menu_opens(int $width, int $height, float $scale, string $agent): void
    {
        $admin = $this->world();

        $this->browse(function (Browser $browser) use ($admin, $width, $height, $scale, $agent) {
            $browser->loginAs($admin)->visit('/dashboard');
            $this->emulateDevice($browser, $width, $height, $scale, true, $agent);

            $sideways = [];
            foreach (self::PHONE_PAGES as $name => $path) {
                $browser->visit($path);
                $browser->waitUsing(10, 100, fn () => $browser->script('return document.readyState;')[0] === 'complete');
                $browser->pause(600);
                $this->assertStringEndsWith($path, parse_url($browser->driver->getCurrentURL(), PHP_URL_PATH), "{$name} went somewhere else");
                $this->assertSame(200, $this->pageStatus($browser), "{$name} did not load");
                $this->assertSame($width, (int) $browser->script('return document.documentElement.clientWidth;')[0], 'emulation lost');
                if (($over = $this->horizontalOverflow($browser)) > 1) {
                    $sideways[] = "{$name} ({$path}) scrolls {$over}px sideways: ".$this->widestOffender($browser);
                }
            }
            $this->assertSame([], $sideways, "Horizontal scroll at {$width}px:\n".implode("\n", $sideways));

            // The menu: closed off-screen, on-screen once the button is tapped.
            $browser->visit('/dashboard')->waitFor('button[aria-label="Open menu"]');
            $this->assertLessThan(0, $this->sidebarLeft($browser), 'the menu shows before it is opened');
            $this->tap($browser, 'button[aria-label="Open menu"]');
            $browser->waitUsing(5, 100, fn () => $this->sidebarLeft($browser) >= 0);
            $this->assertSame('true', $browser->attribute('button[aria-label="Open menu"]', 'aria-expanded'));
            $browser->assertSeeIn('#app-sidebar', 'Children');
        });
    }

    public static function ipads(): array
    {
        return [
            'iPad portrait (820x1180)' => [820, 1180],
            'iPad landscape (1180x820)' => [1180, 820],
        ];
    }

    #[DataProvider('ipads')]
    public function test_BR06_clock_teacher_card_and_room_tablet_gear_work_by_touch(int $width, int $height): void
    {
        $admin = $this->world();
        $teacher = User::where('email', 'tess.touch@example.test')->firstOrFail();
        $admin->setKioskPin('864213');
        RoomTabletCode::put('Toddler', '2104');

        $this->browse(function (Browser $staff, Browser $wall) use ($teacher, $width, $height) {
            // Teacher Attendance: tapping a child's card opens it.
            $staff->loginAs($teacher)->visit('/check-in');
            $this->emulateDevice($staff, $width, $height, 2.0, true, self::IPAD);
            $staff->visit('/check-in')->waitFor('button[data-presence]')->pause(400);
            $this->assertLessThanOrEqual(1, $this->horizontalOverflow($staff), 'Teacher Attendance scrolls sideways');
            $this->tap($staff, 'button[data-presence]');
            $staff->waitUsing(5, 100, fn () => $staff->script("return [...document.querySelectorAll('[role=\"dialog\"][aria-modal]')].some(d => d.getClientRects().length > 0);")[0]);

            // ...and a tap on Clock in signs the child in.
            $this->tapButtonText($staff, 'Clock in');
            $staff->waitUsing(10, 200, fn () => $staff->script("return document.querySelector('button[data-presence]')?.dataset.presence;")[0] === 'in');

            // The front-desk clock: lays out, and its keypad answers a tap.
            $this->emulateDevice($wall, $width, $height, 2.0, true, self::IPAD);
            $wall->visit('/clock')->waitFor('[data-key-back]')->pause(400);
            $this->assertLessThanOrEqual(1, $this->horizontalOverflow($wall), 'the clock scrolls sideways');
            $this->tapButtonText($wall, '1');
            $this->tapButtonText($wall, '2');
            $wall->waitUsing(3, 100, fn () => $this->alpine($wall, '[data-key-back]', 'entry') === '12');

            // The room tablet: gear → an administrator's PIN → the room code.
            $wall->visit('/room')->waitFor('[data-gear]')->pause(400);
            $this->assertLessThanOrEqual(1, $this->horizontalOverflow($wall), 'the room tablet scrolls sideways');
            $this->tap($wall, '[data-gear]');
            $wall->waitUsing(5, 100, fn () => $this->alpine($wall, '[data-gear]', 'step') === 'admin');
            foreach (str_split('864213') as $digit) {
                $this->tapButtonText($wall, $digit);
            }
            $wall->waitForText('Set up this tablet', 10);
            $wall->waitUsing(10, 100, fn () => $this->alpine($wall, '[data-gear]', 'step') === 'setup');
            foreach (str_split('2104') as $digit) {
                $this->tapButtonText($wall, $digit);
            }
            $wall->waitForText('This tablet is now Toddler', 10);
            $this->assertTrue(StaffDevice::tabletsIn('Toddler')->isNotEmpty(), 'the tablet was not paired to Toddler');
        });
    }

    /** An admin, a Toddler teacher and a few children, so the pages have content. */
    private function world(): User
    {
        $admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Dana Devices']);
        User::factory()->create(['role' => 'teacher', 'name' => 'Tess Touch', 'email' => 'tess.touch@example.test', 'employment' => 'FT', 'classroom' => 'Toddler', 'title' => 'Toddler']);
        foreach (['Toddler', 'Toddler', 'Infant', 'Preschool'] as $i => $room) {
            ChildFactory::new()->inRoom($room)->named('Kid'.$i, 'Devicewell')->create(['schedule_days' => [1, 2, 3, 4, 5, 6, 7]]);
        }

        return $admin;
    }

    /** A real touch: touchstart/touchend at the element's centre, as a finger would. */
    private function tap(Browser $browser, string $selector): void
    {
        $point = $browser->driver->executeScript(<<<JS
            const el = document.querySelector(arguments[0]);
            if (! el) return null;
            el.scrollIntoView({block: 'center'});
            const r = el.getBoundingClientRect();
            return {x: r.left + r.width / 2, y: r.top + r.height / 2};
        JS, [$selector]);
        $this->assertNotNull($point, "nothing to tap at {$selector}");
        $this->touchAt($browser, $point['x'], $point['y']);
    }

    /** Tap the visible button whose text is exactly $text (keypad digits). */
    private function tapButtonText(Browser $browser, string $text): void
    {
        $point = $browser->driver->executeScript(<<<'JS'
            const el = [...document.querySelectorAll('button')].find(b => b.getClientRects().length > 0 && getComputedStyle(b).visibility !== 'hidden' && b.textContent.trim() === arguments[0]);
            if (! el) return null;
            const r = el.getBoundingClientRect();
            return {x: r.left + r.width / 2, y: r.top + r.height / 2};
        JS, [$text]);
        $this->assertNotNull($point, "no button \"{$text}\" to tap");
        $this->touchAt($browser, $point['x'], $point['y']);
        $browser->pause(120);
    }

    private function touchAt(Browser $browser, float $x, float $y): void
    {
        $this->cdp($browser, 'Input.dispatchTouchEvent', ['type' => 'touchStart', 'touchPoints' => [['x' => $x, 'y' => $y]]]);
        $this->cdp($browser, 'Input.dispatchTouchEvent', ['type' => 'touchEnd', 'touchPoints' => []]);
    }

    /** A value from the Alpine component that owns $selector. */
    private function alpine(Browser $browser, string $selector, string $key): mixed
    {
        return $browser->driver->executeScript('const el = document.querySelector(arguments[0]); return el ? window.Alpine.$data(el)[arguments[1]] : null;', [$selector, $key]);
    }

    private function sidebarLeft(Browser $browser): float
    {
        return (float) $browser->script("return document.getElementById('app-sidebar').getBoundingClientRect().left;")[0];
    }

    private function pageStatus(Browser $browser): int
    {
        return (int) ($browser->script("return performance.getEntriesByType('navigation')[0]?.responseStatus ?? 200;")[0] ?: 200);
    }

    /** The element sticking out furthest past the right edge, to say where to look. */
    private function widestOffender(Browser $browser): string
    {
        return (string) $browser->script(<<<'JS'
            const vw = document.documentElement.clientWidth;
            let worst = null, right = vw;
            for (const el of document.body.querySelectorAll('*')) {
                const r = el.getBoundingClientRect();
                if (r.width && r.right > right + 1 && getComputedStyle(el).position !== 'fixed') { worst = el; right = r.right; }
            }
            if (! worst) return 'nothing found';
            const id = worst.id ? '#' + worst.id : '';
            const cls = typeof worst.className === 'string' && worst.className ? '.' + worst.className.trim().split(/\s+/).slice(0, 3).join('.') : '';
            return worst.tagName.toLowerCase() + id + cls + ' to ' + Math.round(right) + 'px';
        JS)[0];
    }
}
