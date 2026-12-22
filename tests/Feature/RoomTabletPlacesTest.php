<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Child;
use App\Models\Setting;
use App\Models\StaffDevice;
use App\Models\StaffRoomCheckin;
use App\Models\TimePunch;
use App\Models\User;
use App\Services\StaffPresence;
use App\Services\TimeClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpRoomTablets;
use Tests\TestCase;

/**
 * Kitchen, Chores and Admin on the room tablet, and on the floor plan
 * (Jordan, 22 Dec 2026).
 *  - Kitchen and Chores for anybody; Admin for an administrator account only.
 *  - A place is a check-in with no classroom: never in a ratio.
 *  - Like a room tap, it ends a break and checks them out of a room.
 *  - Kitchen / Chores picked at the front door count there too.
 *  - The floor plan counts who is in each, live.
 * Made-up staff on a test database only.
 */
class RoomTabletPlacesTest extends TestCase
{
    use RefreshDatabase, SetsUpRoomTablets;

    private StaffDevice $tablet;

    private StaffDevice $door;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-15 10:30:00', config('app.timezone')));
        config(['daycare.kiosk.enabled' => true]);

        $this->tablet = new StaffDevice(['name' => 'PreK iPad', 'kind' => StaffDevice::KIND_ROOM, 'classroom' => 'PreK']);
        $this->tablet->token_hash = '';
        $this->tablet->save();

        $this->door = new StaffDevice(['name' => 'Front desk']);
        $this->door->token_hash = '';
        $this->door->save();
    }

    public function test_a_teacher_sees_kitchen_and_chores_but_not_admin(): void
    {
        $this->teacher('Lana Ortiz', '333333');
        $this->clockInAtDoor('333333', 'PreK');
        $this->pair($this->tablet);

        $places = collect($this->postJson(route('room.kiosk.identify'), ['pin' => '333333'])->assertJson(['status' => 'ok'])->json('staff.places'));

        // Admin is shown, greyed out: administrators only.
        $this->assertSame(['kitchen', 'chores', 'admin'], $places->pluck('area')->all());
        $this->assertSame(['kitchen' => true, 'chores' => true, 'admin' => false], $places->pluck('allowed', 'area')->all());
        $this->assertSame('Nobody here right now', $places->firstWhere('area', 'kitchen')['sub']);
        $this->assertSame('Administrators only', $places->firstWhere('area', 'admin')['sub']);

        // Admin pressed anyway, by a teacher: refused, nothing moves.
        $ticket = $this->postJson(route('room.kiosk.identify'), ['pin' => '333333'])->json('ticket');
        $this->postJson(route('room.kiosk.punch'), ['ticket' => $ticket, 'action' => 'check_in', 'place' => 'admin'])->assertJson(['status' => 'stale']);
        $this->assertSame('PreK', app(StaffPresence::class)->status(User::where('name', 'Lana Ortiz')->first())['room']);

        // A place that isn't one is a validation error.
        $ticket = $this->postJson(route('room.kiosk.identify'), ['pin' => '333333'])->json('ticket');
        $this->postJson(route('room.kiosk.punch'), ['ticket' => $ticket, 'action' => 'check_in', 'place' => 'garden'])->assertStatus(422);

        $this->get(route('room.kiosk'))->assertSee('Or somewhere else')->assertSee('data-place-tile', false);
    }

    public function test_an_administrator_also_sees_admin_and_can_check_in_there(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Ray Director', 'classroom' => null]);
        $admin->setKioskPin('777777');
        $this->clockInAtDoor('777777', 'PreK');
        $this->pair($this->tablet);

        $screen = $this->postJson(route('room.kiosk.identify'), ['pin' => '777777'])->assertJson(['status' => 'ok']);
        $this->assertSame(['kitchen' => true, 'chores' => true, 'admin' => true], collect($screen->json('staff.places'))->pluck('allowed', 'area')->all());

        $this->postJson(route('room.kiosk.punch'), ['ticket' => $screen->json('ticket'), 'action' => 'check_in', 'place' => 'admin'])
            ->assertJson(['status' => 'ok'])
            ->assertJsonPath('done.title', 'You’re in Admin')
            ->assertJsonPath('done.sub', 'Checked out of PreK. Checked into Admin at 10:30 AM.');

        $status = app(StaffPresence::class)->status($admin);
        $this->assertSame(StaffPresence::NO_ROOM, $status['state']);
        $this->assertSame('admin', $status['area']);
        $this->assertNull($status['room']);
    }

    public function test_kitchen_from_a_room_is_out_of_the_ratio_and_counted_on_the_floor_plan(): void
    {
        $lana = $this->teacher('Lana Ortiz', '333333');
        Setting::put('rooms.PreK.ratio', 7);
        $this->childrenIn('PreK', 5);
        $this->clockInAtDoor('333333', 'PreK');
        $this->pair($this->tablet);

        $ticket = $this->postJson(route('room.kiosk.identify'), ['pin' => '333333'])->json('ticket');
        $this->postJson(route('room.kiosk.punch'), ['ticket' => $ticket, 'action' => 'check_in', 'place' => 'kitchen'])
            ->assertJson(['status' => 'ok'])
            ->assertJsonPath('done.title', 'You’re in Kitchen')
            // Leaving PreK with five children in it: short, and the office told.
            ->assertJsonPath('done.warning', 'PreK now has 0 teachers for 5 children (needs 1). The office has been told.');

        $this->assertDatabaseHas('staff_room_checkins', ['user_id' => $lana->id, 'classroom' => null, 'area' => 'kitchen', 'ended_at' => null, 'started_via' => StaffRoomCheckin::VIA_TABLET]);
        $this->assertSame(0, app(StaffPresence::class)->teachersIn('PreK')->count());
        $this->assertSame(1, app(StaffPresence::class)->staffInArea('kitchen')->count());
        // A move, not a punch.
        $this->assertSame(1, TimePunch::where('user_id', $lana->id)->count());

        // Keyed again: Kitchen says "You're here", and pressing it again changes nothing.
        $screen = $this->postJson(route('room.kiosk.identify'), ['pin' => '333333']);
        $screen->assertJsonPath('staff.now', 'Now: Kitchen since 10:30 AM');
        $this->assertTrue(collect($screen->json('staff.places'))->firstWhere('area', 'kitchen')['is_here']);
        $this->postJson(route('room.kiosk.punch'), ['ticket' => $screen->json('ticket'), 'action' => 'check_in', 'place' => 'kitchen'])->assertJson(['status' => 'already_here']);

        // The floor plan: Kitchen 1 (Lana), Chores 0, and not on the floor.
        $director = User::factory()->create(['role' => 'admin', 'name' => 'Office Director']);
        $html = $this->actingAs($director)->get(route('floor-plan.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-area="kitchen" data-area-count="1" title="Lana"', $html);
        $this->assertStringContainsString('data-area="chores" data-area-count="0"', $html);
        $this->assertStringContainsString('data-area="admin" data-area-count="0"', $html);
    }

    /**
     * Jordan, 23 Dec 2026: Zameera (home room Transition) checked into PreK on
     * the PreK tablet, and the floor plan still drew her in Transition. The
     * plan follows the tablet; the afternoon forecast keeps the roster.
     */
    public function test_the_floor_plan_puts_a_teacher_in_the_room_picked_on_the_tablet(): void
    {
        $zameera = User::factory()->create(['role' => 'teacher', 'name' => 'Zameera Test', 'classroom' => 'Transition']);
        $zameera->setKioskPin('555555');
        $lana = $this->teacher('Lana Ortiz', '333333');
        $this->clockInAtDoor('555555', 'Transition');
        $this->clockInAtDoor('333333', 'PreK');
        $director = User::factory()->create(['role' => 'admin', 'name' => 'Office Director']);
        $staffIn = fn (string $room) => collect(collect(app(\App\Services\FloorPlan::class)->for($director)['rooms'])->firstWhere('room', $room)['staff'])->pluck('name', 'id');

        // Before the tablet: the home room.
        $this->assertTrue($staffIn('Transition')->has($zameera->id));

        // Zameera picks PreK on the PreK tablet; Lana goes to the Kitchen.
        $this->pair($this->tablet);
        $ticket = $this->postJson(route('room.kiosk.identify'), ['pin' => '555555'])->json('ticket');
        $this->postJson(route('room.kiosk.punch'), ['ticket' => $ticket, 'action' => 'check_in', 'room' => 'PreK'])->assertJson(['status' => 'ok']);
        $ticket = $this->postJson(route('room.kiosk.identify'), ['pin' => '333333'])->json('ticket');
        $this->postJson(route('room.kiosk.punch'), ['ticket' => $ticket, 'action' => 'check_in', 'place' => 'kitchen'])->assertJson(['status' => 'ok']);

        $plan = app(\App\Services\FloorPlan::class)->for($director);
        $rooms = collect($plan['rooms'])->keyBy('room');
        $this->assertFalse($staffIn('Transition')->has($zameera->id));
        $this->assertTrue($staffIn('PreK')->has($zameera->id));
        $here = collect($rooms['PreK']['staff'])->firstWhere('id', $zameera->id);
        $this->assertTrue($here['moved']);
        $this->assertSame('Transition', $here['home']);
        // Kitchen is out of the rooms: Lana is in no room, and PreK counts Zameera alone.
        $this->assertFalse(collect($plan['rooms'])->contains(fn ($r) => collect($r['staff'])->contains('id', $lana->id)));
        $this->assertSame(1, $rooms['PreK']['staffIn']);
        $this->assertSame(0, $rooms['Transition']['staffIn']);

        // The afternoon view is the roster's forecast, not where people stand now.
        $afternoon = collect(app(\App\Services\FloorPlan::class)->for($director, 'afternoon')['rooms'])->keyBy('room');
        $this->assertFalse(collect($afternoon['PreK']['staff'])->contains('id', $zameera->id));
    }

    public function test_a_break_from_chores_comes_back_to_chores_and_a_tap_ends_a_break(): void
    {
        $mia = $this->teacher('Mia Stone', '444444');
        $this->clockInAtDoor('444444', 'PreK');
        $this->pair($this->tablet);

        $ticket = $this->postJson(route('room.kiosk.identify'), ['pin' => '444444'])->json('ticket');
        $this->postJson(route('room.kiosk.punch'), ['ticket' => $ticket, 'action' => 'check_in', 'place' => 'chores'])->assertJson(['status' => 'ok']);

        // Break at the door, then End Break at the door: back to Chores.
        $this->punchAtDoor('444444', 'break_start');
        $this->assertSame(0, app(StaffPresence::class)->staffInArea('chores')->count());
        $this->travel(10)->minutes();
        $this->punchAtDoor('444444', 'break_end');
        $this->assertSame('chores', app(StaffPresence::class)->status($mia)['area']);

        // Break again, and a tap on Kitchen at the tablet ends it there.
        $this->punchAtDoor('444444', 'break_start');
        $this->travel(5)->minutes();
        $this->pair($this->tablet);
        $screen = $this->postJson(route('room.kiosk.identify'), ['pin' => '444444']);
        $screen->assertJsonPath('staff.now', 'On break since 10:40 AM · was in Chores');
        $this->postJson(route('room.kiosk.punch'), ['ticket' => $screen->json('ticket'), 'action' => 'check_in', 'place' => 'kitchen'])
            ->assertJsonPath('done.sub', 'Break ended. Checked into Kitchen at 10:45 AM.');
        $this->assertSame(TimeClock::WORKING, app(TimeClock::class)->state($mia, '2026-10-15'));
        $this->assertSame('kitchen', app(StaffPresence::class)->status($mia)['area']);
    }

    public function test_kitchen_picked_at_the_front_door_counts_in_the_kitchen(): void
    {
        $cook = User::factory()->create(['role' => 'teacher', 'name' => 'Kim Cook', 'login_type' => 'kitchen']);
        $cook->setKioskPin('555555');

        $this->pair($this->door);
        $ticket = $this->postJson(route('clock.kiosk.identify'), ['pin' => '555555'])->assertJson(['status' => 'ok'])->json('ticket');
        $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => 'clock_in', 'workspace' => 'kitchen'])->assertJson(['status' => 'ok']);

        $this->assertDatabaseHas('staff_room_checkins', ['user_id' => $cook->id, 'classroom' => null, 'area' => 'kitchen', 'ended_at' => null]);
        $this->assertSame(['Kim'], app(StaffPresence::class)->staffInArea('kitchen')->map(fn ($r) => $r->user->firstName())->all());

        // Clocked out: no longer counted.
        $this->punchAtDoor('555555', 'clock_out');
        $this->assertSame(0, app(StaffPresence::class)->staffInArea('kitchen')->count());
    }

    public function test_the_front_door_picker_offers_kitchen_chores_and_admin_for_an_admin_only(): void
    {
        $lana = $this->teacher('Lana Ortiz', '333333');
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Ray Director']);
        $admin->setKioskPin('777777');
        $this->pair($this->door);

        $places = fn (string $pin) => collect($this->postJson(route('clock.kiosk.identify'), ['pin' => $pin])->json('staff.places'))->pluck('allowed', 'area')->all();
        $this->assertSame(['kitchen' => true, 'chores' => true, 'admin' => false], $places('333333'));
        $this->assertSame(['kitchen' => true, 'chores' => true, 'admin' => true], $places('777777'));

        // A teacher clocks in to Chores at the door.
        $ticket = $this->postJson(route('clock.kiosk.identify'), ['pin' => '333333'])->json('ticket');
        $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => 'clock_in', 'place' => 'chores'])->assertJson(['status' => 'ok']);
        $this->assertSame('chores', app(StaffPresence::class)->status($lana)['area']);
        $this->assertSame(1, app(StaffPresence::class)->staffInArea('chores')->count());

        // Admin, by a teacher, after a break: refused.
        $this->punchAtDoor('333333', 'break_start');
        $ticket = $this->postJson(route('clock.kiosk.identify'), ['pin' => '333333'])->json('ticket');
        $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => 'break_end', 'place' => 'admin'])->assertJson(['status' => 'stale']);
        // Kitchen after the break: fine.
        $ticket = $this->postJson(route('clock.kiosk.identify'), ['pin' => '333333'])->json('ticket');
        $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => 'break_end', 'place' => 'kitchen'])->assertJson(['status' => 'ok']);
        $this->assertSame('kitchen', app(StaffPresence::class)->status($lana)['area']);

        // The administrator clocks in to Admin.
        $ticket = $this->postJson(route('clock.kiosk.identify'), ['pin' => '777777'])->json('ticket');
        $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => 'clock_in', 'place' => 'admin'])->assertJson(['status' => 'ok']);
        $this->assertSame(1, app(StaffPresence::class)->staffInArea('admin')->count());

        // A place on Clock Out means nothing: refused.
        $ticket = $this->postJson(route('clock.kiosk.identify'), ['pin' => '777777'])->json('ticket');
        $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => 'clock_out', 'place' => 'kitchen'])->assertJson(['status' => 'stale']);

        $this->get(route('clock.kiosk'))->assertSee('data-place-tiles', false)->assertSee('Meetings, errands');
    }

    /* ---- helpers ---- */

    private function teacher(string $name, string $pin): User
    {
        $user = User::factory()->create(['role' => 'teacher', 'name' => $name, 'classroom' => 'PreK']);
        $user->setKioskPin($pin);

        return $user;
    }

    private function childrenIn(string $room, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $child = Child::create(['lan' => $room.$i, 'first_name' => "Kid$i", 'last_name' => $room, 'status' => 'Active', 'classroom' => $room]);
            Attendance::create(['child_id' => $child->id, 'attendance_date' => '2026-10-15', 'session' => 'FULL', 'signed_in_at' => now()->subHours(2)]);
        }
    }

    private function pair(StaffDevice $device): void
    {
        $this->flushSession();
        $this->get(route($device->kioskRoute(), ['token' => $device->issueToken()]))->assertRedirect();
    }

    private function clockInAtDoor(string $pin, string $room): void
    {
        $this->punchAtDoor($pin, 'clock_in', $room);
    }

    private function punchAtDoor(string $pin, string $action, ?string $room = null): void
    {
        $this->pair($this->door);
        $ticket = $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin])->assertJson(['status' => 'ok'])->json('ticket');
        $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => $action, 'room' => $room])->assertJson(['status' => 'ok']);
    }
}
