<?php

namespace Tests\Feature;

use App\Models\KioskEvent;
use App\Models\RoleLog;
use App\Models\StaffDevice;
use App\Models\StaffRoomCheckin;
use App\Models\User;
use App\Services\StaffRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Today's workspace picked at the staff time clock (Dec 2026): someone whose
 * account holds Kitchen or Chores picks it on the clock-in screen, is clocked
 * in outside the ratios, and signing in to AngelNest that day goes straight
 * there instead of to the role picker. Test accounts only.
 */
class KioskWorkspacePickTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-15 07:30:00', config('app.timezone')));
        config(['daycare.kiosk.enabled' => true]);

        $device = new StaffDevice(['name' => 'Front desk', 'location' => 'Lobby']);
        $device->token_hash = '';
        $device->save();
        $this->get(route('clock.kiosk', ['token' => $device->issueToken()]))->assertRedirect();
    }

    private function staff(string $name, string $pin, array $workspaces, ?string $loginType = null): User
    {
        $user = User::factory()->create(['role' => 'teacher', 'name' => $name, 'classroom' => 'PreK', 'login_type' => $loginType, 'allowed_roles' => $workspaces, 'must_change_password' => false, 'password' => 'Test-Password-2026']);
        $user->setKioskPin($pin);

        return $user->fresh();
    }

    private function identify(string $pin)
    {
        return $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin])->assertOk()->assertJson(['status' => 'ok']);
    }

    private function punch(string $pin, string $action, ?string $room = null, ?string $workspace = null)
    {
        $ticket = $this->identify($pin)->json('ticket');

        return $this->postJson(route('clock.kiosk.punch'), ['ticket' => $ticket, 'action' => $action, 'room' => $room, 'workspace' => $workspace])->assertOk();
    }

    public function test_the_clock_in_screen_offers_the_workspaces_the_account_holds(): void
    {
        $this->staff('Tess Both', '111111', ['kitchen', 'chores']);
        $this->staff('Rita Rooms', '222222', []);
        $this->staff('Charlie Chores', '333333', [], 'chores');
        $this->staff('Dana Director', '444444', ['kitchen'])->forceFill(['role' => 'admin', 'login_type' => 'director'])->save();

        $this->assertSame(['chores', 'kitchen'], collect($this->identify('111111')->json('staff.workspaces'))->pluck('role')->all());
        $this->assertSame([], $this->identify('222222')->json('staff.workspaces'));
        $this->assertSame(['chores'], collect($this->identify('333333')->json('staff.workspaces'))->pluck('role')->all());
        // Director is never a tile on the wall: it needs the password.
        $this->assertSame(['kitchen'], collect($this->identify('444444')->json('staff.workspaces'))->pluck('role')->all());

        $this->get(route('clock.kiosk'))->assertOk()->assertSee('data-workspace-picker', false)->assertSee('Working as today');
    }

    public function test_picking_kitchen_clocks_in_outside_the_ratios_and_logs_todays_workspace(): void
    {
        $tess = $this->staff('Tess Both', '111111', ['kitchen', 'chores']);

        $this->punch('111111', 'clock_in', null, 'kitchen')
            ->assertJson(['status' => 'ok', 'action' => 'clock_in', 'workspace' => 'Kitchen', 'room' => null, 'placed' => true]);

        $this->assertDatabaseHas('time_punches', ['user_id' => $tess->id, 'type' => \App\Models\TimePunch::IN]);
        $this->assertDatabaseHas('staff_room_checkins', ['user_id' => $tess->id, 'classroom' => null, 'ended_at' => null, 'started_via' => StaffRoomCheckin::VIA_DOOR]);
        $this->assertSame('Tess Both → Kitchen', KioskEvent::where('kind', 'room')->value('text'));

        $log = RoleLog::where('staff_id', $tess->id)->sole();
        $this->assertSame(['kitchen', RoleLog::SOURCE_KIOSK, null], [$log->role, $log->source, $log->ended_at]);
        $this->assertSame('kitchen', StaffRoles::pickedAtKioskToday($tess));

        // Clocking out ends the day's workspace.
        $this->punch('111111', 'clock_out');
        $this->assertNotNull($log->fresh()->ended_at);
        $this->assertNull(StaffRoles::pickedAtKioskToday($tess));
    }

    public function test_a_workspace_the_account_does_not_hold_is_refused_and_nothing_is_punched(): void
    {
        $rita = $this->staff('Rita Rooms', '222222', ['chores']);

        $this->punch('222222', 'clock_in', null, 'kitchen')->assertJson(['status' => 'stale']);
        $this->punch('222222', 'clock_in', null, 'director')->assertJson(['status' => 'stale']);

        $this->assertDatabaseMissing('time_punches', ['user_id' => $rita->id]);
        $this->assertSame(0, RoleLog::where('staff_id', $rita->id)->count());
    }

    public function test_signing_in_after_picking_at_the_clock_skips_the_role_picker(): void
    {
        $tess = $this->staff('Tess Both', '111111', ['kitchen', 'chores']);
        $this->punch('111111', 'clock_in', null, 'chores');

        $this->post(route('login'), ['email' => $tess->email, 'password' => 'Test-Password-2026'])
            ->assertRedirect(route(StaffRoles::home('chores')));
        $this->assertSame('chores', session(StaffRoles::SESSION_KEY));
    }

    public function test_a_room_at_the_clock_leaves_the_picker_as_it_was(): void
    {
        $tess = $this->staff('Tess Both', '111111', ['kitchen', 'chores']);
        $this->punch('111111', 'clock_in', 'PreK');

        $this->assertSame(0, RoleLog::where('staff_id', $tess->id)->count());
        $this->post(route('login'), ['email' => $tess->email, 'password' => 'Test-Password-2026'])
            ->assertRedirect(route('choose-role'));
    }

    public function test_yesterdays_pick_does_not_carry_over(): void
    {
        $tess = $this->staff('Tess Both', '111111', ['kitchen', 'chores']);
        $this->punch('111111', 'clock_in', null, 'kitchen');

        $this->travelTo(Carbon::parse('2026-10-16 07:30:00', config('app.timezone')));

        $this->assertNull(StaffRoles::pickedAtKioskToday($tess));
    }
}
