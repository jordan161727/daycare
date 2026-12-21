<?php

namespace Tests\Feature;

use App\Models\LoginEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * B-34 follow-up: giving or taking away admin access is recorded — who did it,
 * whose account, from what to what, when and from where — and shown on the
 * person's staff record and in Settings › Login history. Test accounts only.
 */
class AccessChangeAuditTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeOutbound();
        config(['daycare.timesheet.clock.enabled' => false]);
        $this->owner = User::factory()->create(['name' => 'QA Owner', 'role' => 'admin', 'login_type' => 'director', 'must_change_password' => false]);
    }

    private function teacher(): User
    {
        return User::factory()->create(['name' => 'QA Tess', 'role' => 'teacher', 'must_change_password' => false]);
    }

    private function accessRows(User $who)
    {
        return LoginEvent::where('user_id', $who->id)->whereIn('outcome', LoginEvent::ACCESS_CHANGES)->get();
    }

    private function saveRoles(User $who, array $fields)
    {
        return $this->actingAs($this->owner)->withServerVariables(['REMOTE_ADDR' => '10.0.0.7'])
            ->put(route('staff.update', $who), ['name' => $who->name, 'email' => $who->email, 'allowed_roles_sent' => 1, 'director_shown' => 1] + $fields);
    }

    public function test_giving_admin_access_is_one_entry_with_actor_target_and_old_and_new(): void
    {
        $tess = $this->teacher();

        $this->saveRoles($tess, ['allowed_roles' => ['director']])->assertSessionHasNoErrors();

        $rows = $this->accessRows($tess);
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame([LoginEvent::ADMIN_GRANTED, $this->owner->id, 'Teacher → Director', '10.0.0.7'], [$row->outcome, $row->by_user_id, $row->detail, $row->ip_address]);
        $this->assertNotNull($row->created_at);
        $this->assertSame(1, DB::table('activity_log')->where('event', 'admin_granted')->where('subject_id', $tess->id)->count());

        // Saving again with nothing changed writes nothing more.
        $this->saveRoles($tess->fresh(), ['allowed_roles' => ['director']])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->accessRows($tess));
    }

    public function test_taking_admin_access_away_on_the_staff_record_is_one_entry(): void
    {
        $tess = $this->teacher();
        $this->saveRoles($tess, ['allowed_roles' => ['director']]);

        // Refused without the confirm: nothing recorded.
        $this->saveRoles($tess->fresh(), ['classroom_teacher' => 1, 'allowed_roles' => []])->assertSessionHasErrors('login_type');
        $this->assertSame(0, $this->accessRows($tess)->where('outcome', LoginEvent::ADMIN_REMOVED)->count());

        $this->saveRoles($tess->fresh(), ['classroom_teacher' => 1, 'allowed_roles' => [], 'confirm_remove_admin' => 1])->assertSessionHasNoErrors();

        $removed = $this->accessRows($tess)->where('outcome', LoginEvent::ADMIN_REMOVED);
        $this->assertCount(1, $removed);
        $this->assertSame([$this->owner->id, 'Director → Teacher'], [$removed->first()->by_user_id, $removed->first()->detail]);
    }

    public function test_remove_admin_access_on_settings_administrators_is_recorded_too(): void
    {
        $tess = $this->teacher();
        $this->saveRoles($tess, ['allowed_roles' => ['director']]);

        $this->actingAs($this->owner)->post(route('settings.administrators.remove', $tess->fresh()), ['confirmed' => 1])->assertRedirect();

        $removed = $this->accessRows($tess)->where('outcome', LoginEvent::ADMIN_REMOVED);
        $this->assertCount(1, $removed);
        $this->assertSame([$this->owner->id, 'Director → Teacher'], [$removed->first()->by_user_id, $removed->first()->detail]);
    }

    public function test_a_change_that_does_not_touch_admin_access_is_not_an_access_entry(): void
    {
        $tess = $this->teacher();
        $this->saveRoles($tess, ['allowed_roles' => ['kitchen']])->assertSessionHasNoErrors();

        $this->assertSame('kitchen', $tess->fresh()->login_type);
        $this->assertCount(0, $this->accessRows($tess));
    }

    public function test_the_entries_show_on_the_staff_record_and_in_login_history(): void
    {
        $tess = $this->teacher();
        $this->saveRoles($tess, ['allowed_roles' => ['director']]);
        $this->saveRoles($tess->fresh(), ['classroom_teacher' => 1, 'allowed_roles' => [], 'confirm_remove_admin' => 1]);

        $this->actingAs($this->owner)->get(route('staff.show', [$tess, 'tab' => 'details']))->assertOk()
            ->assertSee('data-access-changes', false)
            ->assertSee('Access changes')
            ->assertSee('Admin access given (Teacher → Director) · by QA Owner')
            ->assertSee('Admin access removed (Director → Teacher) · by QA Owner');

        $this->actingAs($this->owner)->get(route('settings.history'))->assertOk()
            ->assertSee('data-access-change="admin_granted"', false)
            ->assertSee('data-access-change="admin_removed"', false)
            ->assertSee('Access · by QA Owner')
            ->assertSee('Teacher → Director')
            ->assertSee('10.0.0.7');

        // Someone with no changes has no list.
        $other = $this->teacher();
        $this->actingAs($this->owner)->get(route('staff.show', [$other, 'tab' => 'details']))->assertOk()->assertDontSee('data-access-changes', false);
    }
}
