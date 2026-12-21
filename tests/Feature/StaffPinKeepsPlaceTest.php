<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA, 15 Dec 2026: /staff/{id} → Time clock → Set PIN went back to wherever
 * the browser said it came from, with the PIN boxes shut and any refusal out
 * of sight, and the message said "Teacher's clock PIN has been set" for a
 * person named "Teacher Tess (test)". It now lands on that person's page at
 * the Time clock, the boxes open beside any reason it was refused, and the
 * message names them as the page does.
 */
class StaffPinKeepsPlaceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $tess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
        $this->tess = User::factory()->create(['name' => 'Teacher Tess (test)', 'role' => 'teacher', 'must_change_password' => false]);
    }

    private function pin(): string
    {
        return str_pad('7', (int) config('kiosk.pin_length'), '3');
    }

    public function test_a_saved_pin_lands_on_the_persons_time_clock_and_names_them(): void
    {
        $this->actingAs($this->admin)
            ->from(route('staff.index'))
            ->post(route('staff.card.pin', $this->tess), ['kiosk_pin' => $this->pin(), 'kiosk_pin_confirmation' => $this->pin()])
            ->assertRedirect(route('staff.show', [$this->tess, 'tab' => 'details']).'#time-clock')
            ->assertSessionHas('success', 'Teacher Tess (test)’s clock PIN has been set.');

        $this->assertTrue($this->tess->fresh()->hasKioskPin());

        $page = $this->actingAs($this->admin)->get(route('staff.show', [$this->tess, 'tab' => 'details']))->assertOk();
        $page->assertSee('id="time-clock"', false);
        $page->assertSee('Teacher Tess (test)’s clock PIN has been set.', false);
        $page->assertDontSee('Teacher’s clock PIN', false);
    }

    public function test_a_refused_pin_comes_back_with_the_boxes_open_and_the_reason_beside_them(): void
    {
        $response = $this->actingAs($this->admin)
            ->from(route('staff.index'))
            ->post(route('staff.card.pin', $this->tess), ['kiosk_pin' => $this->pin(), 'kiosk_pin_confirmation' => '0'.substr($this->pin(), 1)]);

        $place = route('staff.show', [$this->tess, 'tab' => 'details', 'pin' => 1]).'#time-clock';
        $response->assertRedirect($place)->assertSessionHasErrors('kiosk_pin');
        $this->assertFalse($this->tess->fresh()->hasKioskPin());

        $html = $this->actingAs($this->admin)->get(route('staff.show', [$this->tess, 'tab' => 'details', 'pin' => 1]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~data-pin-form>.*?</div>\s*\{?\{?.*?<span[^>]*data-pin-error>The two PINs do not match~s', $html);
        $this->assertStringContainsString('pinForm: true,', $html);
        // The digits are never put back in the boxes.
        $this->assertStringNotContainsString('value="'.$this->pin().'"', $html);
    }

    public function test_the_pin_boxes_start_shut_on_an_ordinary_visit(): void
    {
        $html = $this->actingAs($this->admin)->get(route('staff.show', [$this->tess, 'tab' => 'details']))->assertOk()->getContent();
        $this->assertStringContainsString('pinForm: false,', $html);
        $this->assertStringNotContainsString('data-pin-error', $html);
    }
}
