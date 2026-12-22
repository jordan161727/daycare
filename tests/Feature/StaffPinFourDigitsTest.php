<?php

namespace Tests\Feature;

use App\Console\Commands\KioskDuplicatePins;
use App\Models\RoomTabletCode;
use App\Models\StaffDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Staff PINs are four digits (Jordan, 23 Dec 2026); parents keep six.
 * phpunit.xml holds the rest of the suite at six (it was written that way);
 * this test puts the app's own four back.
 *  - The office sets a 4-digit PIN; six is refused, and so is a room code.
 *  - The front door takes four digits; a 6-digit staff PIN no longer works,
 *    and the Staff page and kiosk:duplicate-pins name it for a new one.
 *  - The parents' door still wants six.
 * Made-up staff on a test database only.
 */
class StaffPinFourDigitsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['kiosk.staff_pin_length' => 4, 'kiosk.pin_length' => 6, 'daycare.kiosk.enabled' => true]);
        $this->travelTo(Carbon::parse('2026-10-15 08:30:00', config('app.timezone')));
        $this->owner = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Owner Director', 'must_change_password' => false]);
    }

    public function test_the_app_default_is_four_for_staff_and_six_for_parents(): void
    {
        $config = require base_path('config/kiosk.php');
        // phpunit.xml sets the env to 6 for the old tests; the file's own default is 4.
        $this->assertStringContainsString("env('KIOSK_STAFF_PIN_LENGTH', 4)", file_get_contents(base_path('config/kiosk.php')));
        $this->assertSame(6, (int) $config['pin_length']);
    }

    public function test_the_office_sets_a_four_digit_pin_and_six_or_a_room_code_is_refused(): void
    {
        $tess = User::factory()->create(['role' => 'teacher', 'name' => 'Tess Test', 'classroom' => 'PreK']);
        RoomTabletCode::put('PreK', '2468');

        $this->actingAs($this->owner)->post(route('staff.card.pin', $tess), ['kiosk_pin' => '135791', 'kiosk_pin_confirmation' => '135791'])
            ->assertSessionHasErrors(['kiosk_pin' => 'A clock PIN is 4 digits.']);
        $this->actingAs($this->owner)->post(route('staff.card.pin', $tess), ['kiosk_pin' => '2468', 'kiosk_pin_confirmation' => '2468'])
            ->assertSessionHasErrors(['kiosk_pin' => 'That is a room tablet’s code. Pick different digits.']);
        $this->assertFalse($tess->fresh()->hasKioskPin());

        $this->actingAs($this->owner)->post(route('staff.card.pin', $tess), ['kiosk_pin' => '1357', 'kiosk_pin_confirmation' => '1357'])
            ->assertSessionHas('success');
        $this->assertSame('set', $tess->fresh()->kioskPinState());

        $html = $this->actingAs($this->owner)->get(route('staff.show', [$tess, 'tab' => 'details']))->getContent();
        $this->assertStringContainsString('4-digit PIN', $html);
        $this->assertStringContainsString('maxlength="4"', $html);
    }

    public function test_the_door_takes_four_digits_and_an_old_six_digit_pin_is_named_for_a_reset(): void
    {
        $door = new StaffDevice(['name' => 'Front desk']);
        $door->token_hash = '';
        $door->save();
        $this->flushSession();
        $this->get(route($door->kioskRoute(), ['token' => $door->issueToken()]))->assertRedirect();

        $new = User::factory()->create(['role' => 'teacher', 'name' => 'New Pin', 'classroom' => 'PreK']);
        $new->setKioskPin('1357');
        $old = User::factory()->create(['role' => 'teacher', 'name' => 'Old Pin', 'classroom' => 'PreK']);
        $old->setKioskPin('864201');

        $this->get(route('clock.kiosk'))->assertOk()->assertSee('4-digit PIN');
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '1357'])->assertJson(['status' => 'ok'])->assertJsonPath('staff.name', 'New Pin');
        // Six digits are not a staff PIN any more.
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '864201'])->assertStatus(422);

        // Named on the Staff page and by the PIN check, for the office.
        $this->assertSame('old', $old->fresh()->kioskPinState());
        $html = $this->actingAs($this->owner)->get(route('staff.show', [$old, 'tab' => 'details']))->getContent();
        $this->assertStringContainsString('data-pin-state="old">Old 6-digit PIN — set a new one', $html);
        $this->assertSame(['Old Pin'], KioskDuplicatePins::wrongLength()->pluck('name')->all());
    }

    public function test_the_parents_door_still_takes_six_digits(): void
    {
        $this->assertSame(6, (int) config('kiosk.pin_length'));
        $this->assertSame(4, (int) config('kiosk.staff_pin_length'));
        $this->assertStringContainsString("'digits:'.(int) config('kiosk.pin_length')", file_get_contents(app_path('Http/Controllers/KioskController.php')));
    }
}
