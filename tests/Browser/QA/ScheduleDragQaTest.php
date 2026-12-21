<?php

namespace Tests\Browser\QA;

use App\Models\StaffShift;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * SC-02: moving staff on the schedule, by dragging and by "click a name and
 * pick a room", saves.
 *
 * The drag is HTML5 drag-and-drop. WebDriver's own drag does not fire those
 * events in Chrome, so the test dispatches dragstart → dragenter → dragover
 * → drop → dragend on the real elements with a real DataTransfer: the page's
 * own handlers run, and the change goes to the server through the page.
 */
class ScheduleDragQaTest extends DuskTestCase
{
    use DatabaseTruncation;

    /** A Monday in the future, so the week is open for editing. */
    private string $week;

    private User $admin;

    private User $emily;

    private User $olivia;

    protected function setUp(): void
    {
        parent::setUp();

        $this->week = now()->next('Monday')->addWeek()->toDateString();
        $this->admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Dana Schedule']);
        $this->emily = $this->teacher('Emily Carter', 'Toddler');
        $this->olivia = $this->teacher('Olivia Turner', 'Toddler');

        // Emily works Toddler on Monday; Olivia is in the "Not working" tray.
        StaffShift::create([
            'week_start' => $this->week, 'user_id' => $this->emily->id, 'shift_date' => $this->week, 'day' => 'MON',
            'starts_at' => 8 * 60, 'ends_at' => 16 * 60, 'classroom' => 'Toddler', 'role' => StaffShift::ROLE_STAFF,
        ]);
    }

    public function test_SC02_dragging_a_name_from_the_tray_into_a_room_adds_a_shift(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openMonday($browser);

            $this->drag($browser,
                "[...document.querySelectorAll('[data-tray] button.tray')].find(b => b.textContent.includes('Olivia Turner'))",
                "document.querySelector('section.rblock[data-room=\"Infant\"]')");
            $this->applyPending($browser);

            $this->assertTrue(StaffShift::where('user_id', $this->olivia->id)->whereDate('shift_date', $this->week)->where('classroom', 'Infant')->exists(), 'the dragged shift was not saved');
            $browser->assertSeeIn('section.rblock[data-room="Infant"]', 'Olivia Turner');
        });
    }

    public function test_SC02_dragging_a_shift_to_another_room_moves_it(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openMonday($browser);

            $this->drag($browser,
                "document.querySelector('section.rblock[data-room=\"Toddler\"] button.bar')",
                "document.querySelector('section.rblock[data-room=\"Infant\"]')");
            $this->applyPending($browser);

            $shifts = StaffShift::where('user_id', $this->emily->id)->whereDate('shift_date', $this->week)->get();
            $this->assertSame(['Infant'], $shifts->pluck('classroom')->unique()->values()->all(), 'the shift did not move to Infant');
            $browser->assertSeeIn('section.rblock[data-room="Infant"]', 'Emily Carter');
        });
    }

    public function test_SC02_click_a_name_and_pick_a_room_adds_a_shift(): void
    {
        $this->browse(function (Browser $browser) {
            $this->openMonday($browser);

            $browser->script("[...document.querySelectorAll('[data-tray] button.tray')].find(b => b.textContent.includes('Olivia Turner')).click()");
            $browser->waitUsing(10, 100, fn () => $browser->script("return [...document.querySelectorAll('[data-selection] button.chip')].some(b => b.offsetParent && b.textContent.trim() === 'Infant')")[0]);
            $browser->script("[...document.querySelectorAll('[data-selection] button.chip')].find(b => b.offsetParent && b.textContent.trim() === 'Infant').click()");
            $this->applyPending($browser);

            $this->assertTrue(StaffShift::where('user_id', $this->olivia->id)->whereDate('shift_date', $this->week)->where('classroom', 'Infant')->exists(), 'the picked shift was not saved');
        });
    }

    private function openMonday(Browser $browser): void
    {
        $browser->loginAs($this->admin)
            ->visit('/staff-schedule?week='.$this->week.'&day=MON&view=room')
            ->waitFor('section.rblock[data-room="Toddler"]')
            ->waitFor('section.rblock[data-room="Infant"]')
            ->waitUsing(10, 100, fn () => $browser->script("return [...document.querySelectorAll('[data-tray] button.tray')].some(b => b.textContent.includes('Olivia Turner'))")[0]);
    }

    /** HTML5 drag from one element to another, through the page's own handlers. */
    private function drag(Browser $browser, string $fromJs, string $toJs): void
    {
        $browser->script(<<<JS
            const from = {$fromJs};
            const to = {$toJs};
            if (! from || ! to) throw new Error('drag source or target missing');
            const dt = new DataTransfer();
            const fire = (el, type) => el.dispatchEvent(new DragEvent(type, { bubbles: true, cancelable: true, dataTransfer: dt }));
            fire(from, 'dragstart');
            fire(to, 'dragenter');
            fire(to, 'dragover');
            fire(to, 'drop');
            fire(from, 'dragend');
        JS);
    }

    /** The pending-change card: wait for its preview, then Apply. */
    private function applyPending(Browser $browser): void
    {
        $apply = '[data-pending] button.btn.pri';
        $browser->waitFor('[data-pending]')
            ->waitUsing(10, 100, fn () => $browser->script("const b = document.querySelector('{$apply}'); return !! b && ! b.disabled;")[0]);
        $browser->script("document.querySelector('{$apply}').click()");
        $browser->waitUsing(10, 100, fn () => $browser->script("const p = document.querySelector('[data-pending]'); return ! p || p.offsetParent === null;")[0]);
    }

    private function teacher(string $name, string $room): User
    {
        return User::factory()->create([
            'name' => $name, 'role' => 'teacher', 'employment' => 'FT', 'title' => $room, 'classroom' => $room,
        ]);
    }
}
