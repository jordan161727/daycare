<?php

namespace Tests\Feature;

use App\Models\StaffDevice;
use App\Models\StaffRoomCheckin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The Role decides access (Jordan, 23 Dec 2026). The "Works as" boxes are
 * gone from the Staff page and the teacher form:
 *  - Lead Teacher, Assistant, Floater, Substitute: classroom teacher only.
 *    Chores is not a person; any teacher picks it on the room tablet.
 *  - Kitchen (was Cook): a Kitchen-only login, listed under Kitchen on the
 *    Staff page, clocked in at the front door with no room to pick.
 *  - Director / Administrator: admin access, the director's to give; the
 *    front door clocks them in to Admin.
 *  - "Not set" leaves access as it is, so nobody changes on deploy.
 * Made-up staff on a test database only.
 */
class RoleDecidesAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-15 08:30:00', config('app.timezone')));
        $this->owner = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Owner Director', 'must_change_password' => false]);
    }

    private function save(User $who, ?string $role, array $extra = [], ?User $by = null)
    {
        return $this->actingAs($by ?? $this->owner)->put(route('staff.update', $who), $extra + [
            'name' => $who->name, 'email' => $who->email, 'job_role' => $role, 'access_from_role' => 1,
        ]);
    }

    public function test_the_works_as_boxes_are_gone_and_the_role_offers_kitchen(): void
    {
        $tess = User::factory()->create(['role' => 'teacher', 'job_role' => 'Assistant']);

        $html = $this->actingAs($this->owner)->get(route('staff.show', $tess))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-allowed-roles', $html);
        $this->assertStringNotContainsString('Works as', $html);
        $this->assertStringContainsString('name="access_from_role" value="1"', $html);
        $this->assertStringContainsString('<option value="Kitchen"', $html);
        $this->assertStringNotContainsString('<option value="Cook"', $html);

        $form = $this->actingAs($this->owner)->get(route('teachers.create'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-allowed-roles', $form);
        $this->assertStringContainsString('name="access_from_role" value="1"', $form);
    }

    public function test_kitchen_makes_a_kitchen_login_listed_under_kitchen(): void
    {
        $sin = User::factory()->create(['role' => 'teacher', 'job_role' => 'Assistant', 'name' => 'Sinyoung Test', 'classroom' => 'PreK']);

        $this->save($sin, 'Kitchen')->assertSessionHasNoErrors();
        $sin->refresh();
        $this->assertSame('kitchen', $sin->login_type);
        $this->assertSame(['kitchen'], $sin->allowedRoles());
        $this->assertSame('Kitchen', $sin->jobRole());

        $html = $this->actingAs($this->owner)->get(route('staff.index'))->getContent();
        $this->assertMatchesRegularExpression('/data-kitchen-list>.*Sinyoung Test.*data-kitchen-pin="none"/s', $html);
        $this->assertDoesNotMatchRegularExpression('/data-off-schedule>.*Sinyoung Test/s', $html);

        // And back to the classroom: a teacher again, Kitchen gone.
        $this->save($sin, 'Lead Teacher')->assertSessionHasNoErrors();
        $sin->refresh();
        $this->assertNull($sin->login_type);
        $this->assertSame(['teacher'], $sin->allowedRoles());
    }

    public function test_a_stored_cook_reads_as_kitchen(): void
    {
        $cook = User::factory()->create(['role' => 'teacher', 'job_role' => 'Cook', 'login_type' => 'kitchen']);

        $this->assertSame('Kitchen', $cook->jobRoleOrLegacy());
        $this->assertTrue(User::jobRoleIs('Kitchen')->whereKey($cook->id)->exists());
    }

    public function test_a_teaching_role_is_classroom_only_and_not_set_keeps_access(): void
    {
        // Lead Teacher with Kitchen ticked under the old boxes.
        $alana = User::factory()->create(['role' => 'teacher', 'job_role' => 'Lead Teacher', 'allowed_roles' => ['kitchen']]);
        $this->assertSame(['teacher', 'kitchen'], $alana->allowedRoles());

        // Saved with no Role: nothing about access changes.
        $this->save($alana, null)->assertSessionHasNoErrors();
        $this->assertSame(['teacher', 'kitchen'], $alana->refresh()->allowedRoles());

        // Saved with her Role: the Role decides — classroom teacher.
        $this->save($alana, 'Lead Teacher')->assertSessionHasNoErrors();
        $this->assertSame(['teacher'], $alana->refresh()->allowedRoles());
    }

    public function test_director_and_administrator_are_the_directors_to_give(): void
    {
        $tess = User::factory()->create(['role' => 'teacher', 'job_role' => 'Assistant', 'name' => 'Tess Test']);
        $office = User::factory()->create(['role' => 'admin', 'job_role' => 'Administrator', 'name' => 'Office Admin', 'must_change_password' => false]);

        // An office admin cannot: refused, nothing saved.
        $this->save($tess, 'Director', [], $office)->assertSessionHasErrors('job_role');
        $tess->refresh();
        $this->assertSame('teacher', $tess->role);
        $this->assertSame('Assistant', $tess->job_role);

        // The director can. Director is the owner's login.
        $this->save($tess, 'Director')->assertSessionHasNoErrors();
        $tess->refresh();
        $this->assertTrue($tess->isAdminAccount());
        $this->assertTrue($tess->isOwner());

        // Administrator: admin access, the office's — not the owner.
        $this->save($tess, 'Administrator')->assertSessionHasNoErrors();
        $tess->refresh();
        $this->assertTrue($tess->isAdminAccount());
        $this->assertFalse($tess->isOwner());
    }

    public function test_moving_an_admin_to_a_teaching_role_asks_first(): void
    {
        $ann = User::factory()->create(['role' => 'admin', 'job_role' => 'Administrator', 'name' => 'Ann Admin']);

        // Not confirmed: refused, still an admin.
        $this->save($ann, 'Assistant')->assertSessionHasErrors('login_type');
        $this->assertTrue($ann->refresh()->isAdminAccount());

        // Confirmed on the form: a classroom teacher.
        $this->save($ann, 'Assistant', ['confirm_remove_admin' => '1'])->assertSessionHasNoErrors();
        $ann->refresh();
        $this->assertFalse($ann->isAdminAccount());
        $this->assertSame(['teacher'], $ann->allowedRoles());

        // The form asks in the browser first.
        $html = $this->actingAs($this->owner)->get(route('staff.show', $this->owner))->getContent();
        $this->assertStringContainsString('data-job-role data-was-admin="1"', $html);
    }

    public function test_the_last_director_cannot_be_made_an_administrator(): void
    {
        $this->save($this->owner, 'Administrator')->assertSessionHasErrors('job_role');
        $this->assertTrue($this->owner->refresh()->isOwner());
    }

    public function test_the_teacher_form_sets_access_from_the_role(): void
    {
        $this->actingAs($this->owner)->post(route('teachers.store'), [
            'name' => 'Kitchen Kay', 'email' => 'kay@example.test', 'job_role' => 'Kitchen', 'access_from_role' => 1,
            'password' => 'Longpassword123', 'password_confirmation' => 'Longpassword123',
        ])->assertSessionHasNoErrors();

        $kay = User::where('email', 'kay@example.test')->sole();
        $this->assertSame(['kitchen'], $kay->allowedRoles());

        // An office admin picking Director: refused, and no account is left behind.
        $office = User::factory()->create(['role' => 'admin', 'job_role' => 'Administrator', 'must_change_password' => false]);
        $this->actingAs($office)->post(route('teachers.store'), [
            'name' => 'Not Made', 'email' => 'notmade@example.test', 'job_role' => 'Director', 'access_from_role' => 1,
            'password' => 'Longpassword123', 'password_confirmation' => 'Longpassword123',
        ])->assertSessionHasErrors('job_role');
        $this->assertFalse(User::where('email', 'notmade@example.test')->exists());
    }

    public function test_kitchen_and_admin_are_clocked_straight_in_at_the_door_and_teachers_pick_a_room(): void
    {
        config(['daycare.kiosk.enabled' => true]);
        $door = new StaffDevice(['name' => 'Front desk']);
        $door->token_hash = '';
        $door->save();
        $this->flushSession();
        $this->get(route($door->kioskRoute(), ['token' => $door->issueToken()]))->assertRedirect();

        $kay = User::factory()->create(['role' => 'teacher', 'job_role' => 'Kitchen', 'login_type' => 'kitchen', 'allowed_roles' => ['kitchen']]);
        $kay->setKioskPin('616161');
        $this->owner->setKioskPin('717171');
        $tess = User::factory()->create(['role' => 'teacher', 'job_role' => 'Assistant', 'classroom' => 'PreK']);
        $tess->setKioskPin('818181');

        foreach ([[$kay, '616161', 'kitchen', 'Straight to Kitchen'], [$this->owner, '717171', 'admin', 'Straight to Admin']] as [$who, $pin, $area, $hint]) {
            $card = $this->postJson(route('clock.kiosk.identify'), ['pin' => $pin])->assertJson(['status' => 'ok']);
            $this->assertSame([['action' => 'clock_in', 'label' => 'Clock In', 'tone' => 'go', 'hint' => $hint, 'picks_room' => false, 'place' => $area, 'auto' => true]], $card->json('staff.actions'));

            // What the page sends at once: clock_in with the place.
            $this->postJson(route('clock.kiosk.punch'), ['ticket' => $card->json('ticket'), 'action' => 'clock_in', 'place' => $area])->assertJson(['status' => 'ok']);
            $this->assertDatabaseHas('staff_room_checkins', ['user_id' => $who->id, 'classroom' => null, 'area' => $area, 'ended_at' => null]);
        }

        // A teacher still picks a room.
        $card = $this->postJson(route('clock.kiosk.identify'), ['pin' => '818181'])->assertJson(['status' => 'ok']);
        $this->assertTrue($card->json('staff.actions.0.picks_room'));
        $this->assertArrayNotHasKey('auto', $card->json('staff.actions.0'));
        $this->assertSame(0, StaffRoomCheckin::where('user_id', $tess->id)->count());
    }
}
