<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA round 7, B-07: five Jace Miller records went in at 7:00 AM – 8:00 PM
 * against a centre that closes at 6:00. Hours outside opening used to be
 * saved and only then flagged; new ones now need the director's tick
 * ("Agreed with the director") to save. Hours already on file are left
 * alone, so a record that has carried them for months still saves.
 */
class HoursOutsideOpeningConfirmTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $message = 'Hours 7:00 AM – 8:00 PM fall outside when the center is open (7:00 AM – 6:00 PM). Check the times, or tick “Agreed with the director” to save them.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
    }

    public function test_add_child_with_hours_outside_opening_asks_for_the_tick(): void
    {
        $form = ['first_name' => 'Jace', 'last_name' => 'Late', 'status' => 'Pending', 'drop_off_time' => '07:00', 'pick_up_time' => '20:00'];

        $this->actingAs($this->admin)->from(route('children.create'))->post(route('children.store'), $form)
            ->assertSessionHasErrors(['confirm_hours' => $this->message]);
        $this->assertSame(0, Child::count(), 'nothing saved without the tick');

        $html = $this->actingAs($this->admin)->get(route('children.create'))->assertOk()->getContent();
        $this->assertStringContainsString('data-hours-confirm-needed', $html);
        $this->assertStringContainsString('name="confirm_hours"', $html);

        $this->actingAs($this->admin)->post(route('children.store'), $form + ['confirm_hours' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('20:00', substr((string) Child::firstOrFail()->pick_up_time, 0, 5));
    }

    public function test_the_schedule_card_asks_too_and_hours_inside_opening_never_do(): void
    {
        $child = Child::create(['lan' => '10001', 'first_name' => 'Ada', 'last_name' => 'Card', 'status' => 'Pending', 'drop_off_time' => '08:00', 'pick_up_time' => '17:00']);
        $card = ['schedule_days' => ['', 1, 2], 'drop_off_time' => '07:00', 'pick_up_time' => '20:00'];

        $this->actingAs($this->admin)->from(route('children.show', $child))->put(route('children.overview', $child), $card)
            ->assertSessionHasErrors(['confirm_hours' => $this->message]);
        $this->assertSame('17:00', substr((string) $child->fresh()->pick_up_time, 0, 5));

        // The card opens again on the question, with the tick.
        $html = $this->actingAs($this->admin)->get(route('children.show', $child))->getContent();
        $this->assertStringContainsString('data-hours-confirm-needed', $html);
        $this->assertStringContainsString('name="confirm_hours"', $html);

        $this->actingAs($this->admin)->put(route('children.overview', $child), $card + ['confirm_hours' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('20:00', substr((string) $child->fresh()->pick_up_time, 0, 5));

        $this->actingAs($this->admin)->put(route('children.overview', $child), ['schedule_days' => ['', 1], 'drop_off_time' => '08:30', 'pick_up_time' => '17:30'])
            ->assertSessionHasNoErrors();
    }

    public function test_hours_already_on_file_save_without_the_question(): void
    {
        // Hours on file past the 6:00 PM close.
        $child = Child::create(['lan' => '10002', 'first_name' => 'Kai', 'last_name' => 'Early', 'status' => 'Pending', 'drop_off_time' => '07:00', 'pick_up_time' => '19:00']);

        $this->actingAs($this->admin)->put(route('children.overview', $child), ['schedule_days' => ['', 1, 3], 'drop_off_time' => '07:00', 'pick_up_time' => '19:00', 'nickname' => 'K'])
            ->assertSessionHasNoErrors()->assertSessionHas('hours_warning');
        $this->assertSame('K', $child->fresh()->nickname);

        $this->actingAs($this->admin)->put(route('children.update', $child), ['first_name' => 'Kai', 'last_name' => 'Early', 'status' => 'Pending', 'drop_off_time' => '07:00', 'pick_up_time' => '19:00'])
            ->assertSessionHasNoErrors();
    }
}
