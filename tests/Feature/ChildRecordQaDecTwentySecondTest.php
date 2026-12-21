<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA, 22 Dec 2026, on the child record:
 *  2a. A refused Schedule save says why inside the card, not off-screen.
 *  4.  A withdrawal still to come can be cancelled (and is in the history);
 *      Withdraw… gives way to Cancel withdrawal; the Leaving banner is a row.
 *  8.  Saving the Schedule card says "Schedule saved."
 * Made-up children on a test database.
 */
class ChildRecordQaDecTwentySecondTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-22 10:00:00'));
        $this->admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
    }

    public function test_a_refused_schedule_save_says_why_inside_the_card(): void
    {
        $child = $this->child();
        $page = route('children.show', $child);

        $this->actingAs($this->admin)->from($page)
            ->put(route('children.overview', $child), ['_card' => 'schedule', 'schedule_days' => ['', 1], 'drop_off_time' => '15:00', 'pick_up_time' => '09:00'])
            ->assertRedirect($page)
            ->assertSessionHasErrors('pick_up_time');

        $html = $this->actingAs($this->admin)->get($page)->assertOk()->getContent();
        // In the card, focusable, and not repeated at the top of the page.
        $this->assertMatchesRegularExpression('#data-card-form="schedule">.*?<p class="cr-card-err" role="alert" tabindex="-1" data-card-error>Pick-up has to be after drop-off\.</p>#s', $html);
        $this->assertStringNotContainsString('<div class="cr-flash bad" role="alert">Pick-up has to be after drop-off.</div>', $html);
        // The card comes back open on what was typed.
        $this->assertStringContainsString('name="drop_off_time" value="15:00"', $html);
        $this->assertStringContainsString("querySelector('[data-card-error]')", $html);
    }

    public function test_saving_the_schedule_card_says_schedule_saved(): void
    {
        $child = $this->child();

        $this->actingAs($this->admin)->put(route('children.overview', $child), ['schedule_days' => ['', 1, 2], 'drop_off_time' => '08:00', 'pick_up_time' => '16:00'])
            ->assertSessionHas('success', fn ($m) => str_starts_with($m, 'Schedule saved.'));
    }

    public function test_a_withdrawal_still_to_come_can_be_cancelled(): void
    {
        $child = $this->child();
        $this->actingAs($this->admin)->post(route('children.withdraw', $child), ['last_day' => '2026-10-23', 'reason' => 'Changed provider', 'could_return' => 'Not sure', 'note' => 'Two weeks notice'])->assertRedirect();

        // Leaving: the banner offers Cancel withdrawal; the menu no longer offers Withdraw….
        $html = $this->actingAs($this->admin)->get(route('children.show', $child))->assertOk()->getContent();
        $this->assertStringContainsString('data-banner="leaving"', $html);
        $this->assertStringContainsString('data-cancel-withdrawal>Cancel withdrawal</button>', $html);
        $this->assertStringContainsString('data-menu-cancel-withdrawal', $html);
        $this->assertStringNotContainsString('Withdraw…</button>', $html);
        $this->assertStringContainsString('Already leaving — last day Oct 23', $html);

        $this->actingAs($this->admin)->post(route('children.withdraw.cancel', $child))
            ->assertRedirect(route('children.show', $child))
            ->assertSessionHas('success', 'Ella\'s withdrawal is cancelled — they stay enrolled.');

        $child->refresh();
        $this->assertSame('Active', $child->status);
        $this->assertNull($child->withdrawn_on);
        $this->assertNull($child->withdrawal_reason);
        $this->assertNull($child->withdrawal_note);
        $this->assertNull($child->could_return);

        $line = $child->statusChanges()->first();
        $this->assertSame('withdrawal_cancelled', $line->event);
        $this->assertSame('Withdrawal cancelled · staying', $line->summary());
        $this->assertSame('Was leaving after Oct 23, 2026 · Changed provider', $line->note);
        $this->assertSame('ok', $line->tone());

        // Back to normal: no banner, Withdraw… offered again.
        $html = $this->actingAs($this->admin)->get(route('children.show', $child))->getContent();
        $this->assertStringNotContainsString('data-banner="leaving"', $html);
        $this->assertStringContainsString('Withdraw…</button>', $html);

        // The nightly command now leaves them on the roll.
        $this->travelTo(Carbon::parse('2026-10-24 00:10:00'));
        $this->artisan('children:sync-enrollments')->assertSuccessful();
        $this->assertSame('Active', $child->fresh()->status);
    }

    public function test_only_a_pending_withdrawal_can_be_cancelled_and_only_by_the_director(): void
    {
        $active = $this->child();
        $this->actingAs($this->admin)->post(route('children.withdraw.cancel', $active))->assertStatus(422);

        $gone = $this->child(['lan' => '10002', 'status' => 'Inactive', 'withdrawn_on' => '2026-10-01']);
        $this->actingAs($this->admin)->post(route('children.withdraw.cancel', $gone))->assertStatus(422);

        $leaving = $this->child(['lan' => '10003', 'withdrawn_on' => '2026-10-30']);
        $teacher = User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler', 'must_change_password' => false]);
        $this->actingAs($teacher)->post(route('children.withdraw.cancel', $leaving))->assertForbidden();
        $this->assertNotNull($leaving->fresh()->withdrawn_on);
        $this->actingAs($teacher)->get(route('children.show', $leaving))->assertOk()
            ->assertSee('data-banner="leaving"', false)->assertDontSee('data-cancel-withdrawal', false);
    }

    public function test_the_status_banner_is_laid_out_as_a_row(): void
    {
        // .ch .sec (column) outranked .cr-banner, making a 300px-tall gap.
        $child = $this->child(['withdrawn_on' => '2026-10-22']);
        $this->actingAs($this->admin)->get(route('children.show', $child))->assertOk()
            ->assertSee('.ch .sec.cr-banner, .cr-banner { flex-direction: row;', false);
    }

    private function child(array $attributes = []): Child
    {
        return Child::create($attributes + [
            'lan' => '10001', 'status' => 'Active', 'first_name' => 'Ella', 'last_name' => 'Foster',
            'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'birth_date' => '2024-04-05',
        ]);
    }
}
