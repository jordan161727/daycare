<?php

namespace Tests\Feature\QA;

use App\Models\TimePunch;
use App\Models\User;
use App\Services\StaffKiosk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * QA automation, Dec 2026, K-06 / S-04: the staff time-clock card.
 *
 * Issued from the staff page as a printable image; scanned at /clock it does
 * exactly what the person's PIN does; reprinting retires the old card; an
 * Inactive person's card is refused.
 *
 * The code itself is never shown again after issue (it is hashed into the
 * row), so the test reads it from where the controller holds it for printing
 * — the cache key 'staff-card:{id}' — which is what the PNG encodes.
 */
class KioskCardsQaTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private const PIN = '481526';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeOutbound();
        $this->travelTo(Carbon::parse('2026-12-16 07:50:00'));
        config(['daycare.kiosk.enabled' => true, 'kiosk.pin_length' => 6]);
    }

    public function test_K06_S04_issuing_a_card_returns_a_png_card_image(): void
    {
        $admin = $this->admin();
        $staff = $this->staff();

        $this->actingAs($admin)->post(route('staff.card.issue', $staff))->assertRedirect()->assertSessionHas('success');
        $this->assertTrue($staff->fresh()->hasCard());

        $png = $this->actingAs($admin)->get(route('staff.card.download', $staff))->assertOk();
        $this->assertSame('image/png', $png->headers->get('Content-Type'));
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png->getContent(), 'The card download is not a PNG.');
        $this->assertNotFalse(@imagecreatefromstring($png->getContent()), 'The card PNG does not open as an image.');
    }

    public function test_K06_S04_card_code_at_the_scanner_does_what_the_pin_does(): void
    {
        $staff = $this->staff();
        $staff->setKioskPin(self::PIN);
        $card = $this->issueCardAsAdmin($staff);

        auth()->logout();

        // Who it is: the same person, the same screen, whichever is presented.
        $byCard = $this->identify(['card' => $card])->assertOk()->assertJson(['status' => 'ok']);
        $byPin = $this->identify(['pin' => self::PIN])->assertOk()->assertJson(['status' => 'ok']);
        $this->assertSame($byPin->json('staff'), $byCard->json('staff'));
        $this->assertSame('clock_in', $byCard->json('staff.actions.0.action'));

        // Morning by card, afternoon by PIN: the same outcomes.
        $cardIn = $this->press(['card' => $card], 'clock_in');
        $this->travelTo(Carbon::parse('2026-12-16 12:00:00'));
        $cardOut = $this->press(['card' => $card], 'clock_out');

        $this->travelTo(Carbon::parse('2026-12-16 13:00:00'));
        $pinIn = $this->press(['pin' => self::PIN], 'clock_in');
        $this->travelTo(Carbon::parse('2026-12-16 17:00:00'));
        $pinOut = $this->press(['pin' => self::PIN], 'clock_out');

        foreach ([[$cardIn, $pinIn, 'clock_in'], [$cardOut, $pinOut, 'clock_out']] as [$viaCard, $viaPin, $action]) {
            $this->assertSame('ok', $viaCard->json('status'), "$action by card: ".$viaCard->getContent());
            $this->assertSame('ok', $viaPin->json('status'), "$action by PIN: ".$viaPin->getContent());
            $this->assertSame($viaPin->json('action'), $viaCard->json('action'));
            $this->assertSame($viaPin->json('title'), $viaCard->json('title'));
            $this->assertSame($viaPin->json('staff.state_label'), $viaCard->json('staff.state_label'));
        }

        // The same punches, differing only in how the person was recognised.
        $punches = TimePunch::where('user_id', $staff->id)->orderBy('id')->get();
        $this->assertSame([TimePunch::IN, TimePunch::OUT, TimePunch::IN, TimePunch::OUT], $punches->pluck('type')->all());
        $this->assertSame(
            [StaffKiosk::METHOD_CARD, StaffKiosk::METHOD_CARD, StaffKiosk::METHOD_PIN, StaffKiosk::METHOD_PIN],
            $punches->pluck('method')->all(),
        );
    }

    public function test_K06_S04_after_reprint_the_old_card_is_refused(): void
    {
        $staff = $this->staff();
        $old = $this->issueCardAsAdmin($staff);

        // "Reprint card" is issuing again: there is no copy of the old code to reprint from.
        $new = $this->issueCardAsAdmin($staff);
        $this->assertNotSame($old, $new);
        $this->actingAs($this->admin())->get(route('staff.card.download', $staff))->assertOk();

        auth()->logout();

        $this->identify(['card' => $old])->assertOk()->assertExactJson(['status' => 'not_found']);
        $this->identify(['card' => $new])->assertOk()->assertJson(['status' => 'ok']);

        $this->assertSame('ok', $this->press(['card' => $new], 'clock_in')->json('status'));
        $this->assertSame(1, TimePunch::where('user_id', $staff->id)->count());
    }

    public function test_K06_S04_an_inactive_persons_card_is_refused(): void
    {
        $staff = $this->staff();
        $card = $this->issueCardAsAdmin($staff);

        $staff->forceFill(['employment' => 'INACTIVE'])->save();
        auth()->logout();

        $this->identify(['card' => $card])->assertOk()->assertExactJson(['status' => 'inactive']);
        $this->assertSame(0, TimePunch::where('user_id', $staff->id)->count());
    }

    /* ------------------------------------------------------------- helpers */

    /** Issue through the staff page's button and return the code the printed card carries. */
    private function issueCardAsAdmin(User $staff): string
    {
        $this->actingAs($this->admin())->post(route('staff.card.issue', $staff))->assertRedirect();

        $code = Cache::get('staff-card:'.$staff->id);
        $this->assertIsString($code, 'No card code is held for printing after issue.');

        return $code;
    }

    private function identify(array $credential): TestResponse
    {
        return $this->postJson(route('clock.kiosk.identify'), $credential);
    }

    private function press(array $credential, string $action): TestResponse
    {
        $ticket = $this->identify($credential)->assertOk()->json('ticket');
        $this->assertNotNull($ticket, 'The clock did not recognise '.json_encode(array_keys($credential)));

        return $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => $action])->assertOk();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
    }

    private function staff(): User
    {
        return User::factory()->create(['role' => 'teacher', 'classroom' => 'Toddler', 'name' => 'Qa Clockwell', 'employment' => 'FT', 'must_change_password' => false]);
    }
}
