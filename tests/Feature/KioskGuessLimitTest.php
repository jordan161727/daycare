<?php

namespace Tests\Feature;

use App\Models\LoginEvent;
use App\Models\TimePunch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Wrong cards and PINs at the signed-out screens (KioskGuessLimit).
 *
 * Reported: nine wrong six-digit PINs in a row at /clock were each checked,
 * with no delay and no lockout. Now five wrong ones in five minutes stop the
 * screen checking for five minutes.
 */
class KioskGuessLimitTest extends TestCase
{
    use RefreshDatabase;

    private const WRONG = ['111111', '222222', '333333', '444444', '555555', '666666'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-09-21 07:52:00'));
        config(['daycare.kiosk.enabled' => true]);
    }

    public function test_the_sixth_try_is_refused_even_with_a_valid_pin(): void
    {
        $staff = $this->staffWithPin('482121');

        foreach (array_slice(self::WRONG, 0, 5) as $pin) {
            $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin])
                ->assertOk()
                ->assertJson(['status' => 'not_found']);
        }

        // The right PIN, sixth: not even looked up.
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '482121'])
            ->assertStatus(429)
            ->assertExactJson(['status' => 'blocked', 'minutes' => 5]);

        $this->assertNull(session('staff_clock.ticket'));
        // Nor counted against the account that PIN belongs to.
        $this->assertSame(0, (int) $staff->fresh()->kiosk_failed_attempts);
    }

    public function test_six_wrong_pins_the_sixth_is_refused(): void
    {
        foreach (array_slice(self::WRONG, 0, 5) as $pin) {
            $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin])->assertOk();
        }

        $this->postJson(route('clock.kiosk.identify'), ['pin' => self::WRONG[5]])
            ->assertStatus(429)
            ->assertJson(['status' => 'blocked']);
    }

    public function test_every_attempt_is_logged_blocked_ones_too(): void
    {
        foreach (self::WRONG as $pin) {
            $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin]);
        }
        $this->postJson(route('clock.kiosk.identify'), ['card' => 'SOME-CARD-CODE-0001']);

        $this->assertSame(5, LoginEvent::where('outcome', LoginEvent::KIOSK_FAILED)->count());
        $this->assertSame(2, LoginEvent::where('outcome', LoginEvent::KIOSK_BLOCKED)->count());
        $this->assertSame(['pin', 'card'], LoginEvent::where('outcome', LoginEvent::KIOSK_BLOCKED)->orderBy('id')->pluck('method')->all());

        $blocked = LoginEvent::where('outcome', LoginEvent::KIOSK_BLOCKED)->first();
        $this->assertTrue($blocked->failed());
        $this->assertTrue($blocked->fromKiosk());
        $this->assertSame('Blocked at kiosk: too many tries', $blocked->label());
        $this->assertSame(7, LoginEvent::failures()->count());
    }

    public function test_card_scans_count_toward_the_same_limit(): void
    {
        $staff = User::factory()->create(['role' => 'teacher', 'name' => 'Jana Mercado']);
        $card = $staff->issueCard();

        foreach (['111111', '222222', '333333'] as $pin) {
            $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin]);
        }
        $this->postJson(route('clock.kiosk.identify'), ['card' => 'NOT-A-REAL-CARD-0001'])->assertJson(['status' => 'not_found']);
        $this->postJson(route('clock.kiosk.identify'), ['card' => 'NOT-A-REAL-CARD-0002'])->assertJson(['status' => 'not_found']);

        // A real card is refused as well once the screen is blocked.
        $this->postJson(route('clock.kiosk.identify'), ['card' => $card])
            ->assertStatus(429)
            ->assertJson(['status' => 'blocked']);
    }

    public function test_a_successful_punch_does_not_reset_the_count(): void
    {
        $this->staffWithPin('482121');

        foreach (array_slice(self::WRONG, 0, 4) as $pin) {
            $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin]);
        }

        // Somebody else clocks in properly in between.
        $ticket = $this->postJson(route('clock.kiosk.identify'), ['pin' => '482121'])
            ->assertJson(['status' => 'ok'])->json('ticket');
        $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => 'clock_in'])
            ->assertJson(['status' => 'ok']);
        $this->assertSame(1, TimePunch::count());

        // The guesser's fifth still counts as their fifth.
        $this->postJson(route('clock.kiosk.identify'), ['pin' => self::WRONG[4]])->assertOk();
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '482121'])->assertStatus(429);
    }

    public function test_the_block_lifts_after_five_minutes(): void
    {
        $this->staffWithPin('482121');

        foreach (array_slice(self::WRONG, 0, 5) as $pin) {
            $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin]);
        }
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '482121'])->assertStatus(429);

        $this->travel(4)->minutes();
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '482121'])->assertStatus(429);

        $this->travel(61)->seconds();
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '482121'])
            ->assertOk()
            ->assertJson(['status' => 'ok']);
    }

    public function test_one_blocked_screen_does_not_block_another(): void
    {
        $this->staffWithPin('482121');

        foreach (array_slice(self::WRONG, 0, 5) as $pin) {
            $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin]);
        }
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '482121'])->assertStatus(429);

        // Another clock in the same building: a different device.
        $this->flushSession();

        $this->postJson(route('clock.kiosk.identify'), ['pin' => '482121'])
            ->assertOk()
            ->assertJson(['status' => 'ok']);
    }

    public function test_throwing_away_the_device_cookie_does_not_buy_endless_tries(): void
    {
        $this->staffWithPin('482121');

        // Four "devices" of five wrong PINs each: twenty from one address.
        for ($device = 0; $device < 4; $device++) {
            $this->flushSession();

            foreach (array_slice(self::WRONG, 0, 5) as $pin) {
                $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin]);
            }
        }

        $this->flushSession();
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '482121'])
            ->assertStatus(429)
            ->assertJson(['status' => 'blocked']);
    }

    public function test_the_room_tablet_is_held_to_the_same_limit(): void
    {
        $this->staffWithPin('482121');

        foreach (array_slice(self::WRONG, 0, 5) as $pin) {
            $this->postJson(route('room.kiosk.identify'), ['pin' => $pin])->assertOk();
        }

        $this->postJson(route('room.kiosk.identify'), ['pin' => '482121'])
            ->assertStatus(429)
            ->assertJson(['status' => 'blocked']);
    }

    public function test_the_screens_say_too_many_tries(): void
    {
        $this->get(route('clock.kiosk'))->assertOk()->assertSee('Too many tries — ask the office.', false);
        $this->get(route('room.kiosk'))->assertOk()->assertSee('Too many tries — ask the office.', false);
    }

    private function staffWithPin(string $pin): User
    {
        $staff = User::factory()->create(['role' => 'teacher', 'name' => 'Grace Okafor']);
        $staff->setKioskPin($pin);

        return $staff;
    }
}
