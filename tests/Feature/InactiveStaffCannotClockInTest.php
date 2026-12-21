<?php

namespace Tests\Feature;

use App\Models\LoginEvent;
use App\Models\TimePunch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA B-26, 16 Dec 2026: Chores Charlie (test) was set to Employment
 * "Inactive" with a PIN on file, and keying it at /clock still offered
 * "Clock In". A right PIN or card of somebody who may not clock in is now
 * refused at the clock and at the room tablet, with a message to ask the
 * office, written to login history, and never punched.
 */
class InactiveStaffCannotClockInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-16 07:52:00'));
        config(['daycare.kiosk.enabled' => true]);
    }

    private function staff(array $attributes, string $pin): User
    {
        $user = User::factory()->create($attributes + ['role' => 'teacher', 'must_change_password' => false]);
        $user->setKioskPin($pin);

        return $user;
    }

    public function test_an_inactive_staff_pin_is_refused_at_the_clock_and_logged(): void
    {
        $charlie = $this->staff(['name' => 'Chores Charlie (test)', 'login_type' => 'chores', 'employment' => 'INACTIVE'], '482121');

        $this->postJson(route('clock.kiosk.identify'), ['pin' => '482121'])
            ->assertOk()->assertExactJson(['status' => 'inactive']);

        $this->assertNull(session('staff_clock.ticket'), 'no ticket, so no Clock In to press');
        $this->assertSame(0, TimePunch::count());
        $event = LoginEvent::where('outcome', LoginEvent::KIOSK_INACTIVE)->sole();
        $this->assertSame($charlie->id, $event->user_id);
        $this->assertSame('Refused at kiosk: not active', $event->label());
        $this->assertTrue($event->failed());
        $this->assertSame(1, LoginEvent::failures()->count(), "listed with the failed attempts");
        // A right PIN is not a guess: nothing counted against the screen or the account.
        $this->assertSame(0, (int) $charlie->fresh()->kiosk_failed_attempts);
    }

    public function test_an_inactive_staff_pin_is_refused_at_the_room_tablet(): void
    {
        $this->staff(['name' => 'Inactive Ida', 'employment' => 'INACTIVE'], '593232');

        $this->postJson(route('room.kiosk.identify'), ['pin' => '593232'])
            ->assertOk()->assertJson(['status' => 'inactive']);
        $this->assertNull(session('room_tablet.ticket'));
        $this->assertSame(0, TimePunch::count());
        $this->assertSame(1, LoginEvent::where('outcome', LoginEvent::KIOSK_INACTIVE)->count());
    }

    public function test_made_inactive_between_the_scan_and_the_press_is_not_punched(): void
    {
        $tess = $this->staff(['name' => 'Teacher Tess (test)'], '604343');

        $ticket = $this->postJson(route('clock.kiosk.identify'), ['pin' => '604343'])->assertJson(['status' => 'ok'])->json('ticket');
        $tess->forceFill(['employment' => 'INACTIVE'])->save();

        $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => 'clock_in'])
            ->assertOk()->assertJson(['status' => 'inactive']);
        $this->assertSame(0, TimePunch::count());
    }

    public function test_active_staff_still_clock_in_and_the_screens_say_why(): void
    {
        $this->staff(['name' => 'Active Ava', 'employment' => 'FT'], '715454');
        $this->postJson(route('clock.kiosk.identify'), ['pin' => '715454'])->assertJson(['status' => 'ok']);

        foreach (['clock/kiosk', 'room/kiosk'] as $view) {
            $this->assertStringContainsString("inactive:  { kind: 'bad',  title: 'This PIN or card isn’t active — ask the office.'", file_get_contents(resource_path("views/{$view}.blade.php")), $view);
        }
    }
}
