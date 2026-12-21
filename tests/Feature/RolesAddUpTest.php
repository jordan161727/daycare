<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\StaffRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * B-36 (Dec 2026): extra roles ADD to a person's own role instead of
 * replacing it. Teacher Tess with Chores and Director chooses between
 * Classroom teacher, Chores and Director, and each gives the right access.
 * Plus the follow-up: removing your OWN admin access lands you on the home
 * of the role you still have, not on a 403. Test accounts only.
 */
class RolesAddUpTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private const PASSWORD = 'Test-Password-2026';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeOutbound();
        config(['daycare.timesheet.clock.enabled' => false]);
        $this->owner = User::factory()->create(['name' => 'QA Owner', 'role' => 'admin', 'login_type' => 'director', 'job_role' => 'Director', 'must_change_password' => false, 'password' => self::PASSWORD]);
    }

    private function tess(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Teacher Tess (test)', 'role' => 'teacher', 'login_type' => null, 'job_role' => 'Assistant',
            'classroom' => 'Infant', 'classrooms' => ['Infant'], 'must_change_password' => false, 'password' => self::PASSWORD,
        ], $overrides));
    }

    private function save(User $who, array $fields, ?User $by = null)
    {
        return $this->actingAs($by ?? $this->owner)->put(route('staff.update', $who), [
            'name' => $who->name, 'email' => $who->email, 'allowed_roles_sent' => 1, 'director_shown' => 1,
        ] + $fields);
    }

    private function signIn(User $who): void
    {
        auth()->logout();
        $this->flushSession();
        $this->post(route('login'), ['email' => $who->email, 'password' => self::PASSWORD]);
    }

    public function test_chores_and_director_are_added_to_classroom_teacher(): void
    {
        $tess = $this->tess();

        $this->save($tess, ['classroom_teacher' => 1, 'allowed_roles' => ['chores', 'director']])->assertSessionHasNoErrors();

        $tess->refresh();
        $this->assertSame(['teacher', 'chores', 'director'], $tess->allowedRoles());
        $this->assertTrue($tess->isAdminAccount());
        // Her own role is still Classroom teacher, in her own room.
        $this->assertSame('teacher', $tess->baseRole());
        $this->assertSame('teacher', $tess->base_role);
        $this->assertSame(['Infant', ['Infant']], [$tess->classroom, $tess->classrooms]);
        // The audit entries are still written.
        $this->assertSame(1, DB::table('activity_log')->where('event', 'admin_granted')->where('subject_id', $tess->id)->count());

        $this->actingAs($this->owner)->get(route('staff.show', [$tess, 'tab' => 'details']))->assertOk()
            ->assertSee('Yes · Teacher, Chores, Director');
    }

    public function test_saving_extras_again_never_changes_her_own_role(): void
    {
        $tess = $this->tess();
        $this->save($tess, ['classroom_teacher' => 1, 'allowed_roles' => ['chores', 'director']]);
        $this->save($tess->fresh(), ['classroom_teacher' => 1, 'allowed_roles' => ['director']])->assertSessionHasNoErrors();
        $this->save($tess->fresh(), ['classroom_teacher' => 1, 'allowed_roles' => ['kitchen', 'director']])->assertSessionHasNoErrors();

        $tess->refresh();
        $this->assertSame('teacher', $tess->base_role);
        $this->assertSame(['teacher', 'kitchen', 'director'], $tess->allowedRoles());
    }

    public function test_each_of_the_three_choices_gives_the_right_access(): void
    {
        $tess = $this->tess();
        $this->save($tess, ['classroom_teacher' => 1, 'allowed_roles' => ['chores', 'director']]);
        $tess->refresh();

        $this->signIn($tess);
        $this->get(route('choose-role'))->assertOk()
            ->assertSee('data-role-option="teacher"', false)
            ->assertSee('data-role-option="chores"', false)
            ->assertSee('data-role-option="director"', false);

        // Classroom teacher: a teacher's pages, not the director's.
        $this->post(route('choose-role.store'), ['role' => 'teacher'])->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('staff.index'))->assertForbidden();
        $this->get(route('settings.index'))->assertForbidden();
        $this->assertTrue($tess->fresh()->isAdminAccount(), 'working as Teacher never changes the stored role');

        // Chores: its own menu only.
        $this->post(route('switch-role'))->assertRedirect(route('choose-role'));
        $this->post(route('choose-role.store'), ['role' => 'chores'])->assertRedirect(route('chores.index'));
        $this->get(route('chores.index'))->assertOk();
        $this->get(route('dashboard'))->assertForbidden();
        $this->get(route('staff.index'))->assertForbidden();

        // Director: the password again, then everything.
        $this->post(route('switch-role'));
        $this->post(route('choose-role.store'), ['role' => 'director'])->assertSessionHasErrors('password');
        $this->post(route('choose-role.store'), ['role' => 'director', 'password' => self::PASSWORD])->assertRedirect(route('dashboard'));
        $this->get(route('staff.index'))->assertOk();
    }

    public function test_removing_the_extras_leaves_exactly_teacher(): void
    {
        $tess = $this->tess();
        $this->save($tess, ['classroom_teacher' => 1, 'allowed_roles' => ['chores', 'director']]);

        $this->save($tess->fresh(), ['classroom_teacher' => 1, 'allowed_roles' => [], 'confirm_remove_admin' => 1])->assertSessionHasNoErrors();

        $tess->refresh();
        $this->assertSame(['teacher'], $tess->allowedRoles());
        $this->assertSame(['teacher', null], [$tess->role, $tess->login_type]);
        $this->assertSame(['Infant', ['Infant']], [$tess->classroom, $tess->classrooms]);
        $this->actingAs($this->owner)->get(route('staff.show', [$tess, 'tab' => 'details']))->assertSee('Yes · Teacher</b>', false);
    }

    public function test_a_chores_person_given_director_keeps_chores(): void
    {
        $charlie = $this->tess(['name' => 'Chores Charlie (test)', 'login_type' => 'chores', 'classroom' => null, 'classrooms' => []]);
        $this->assertSame(['chores'], $charlie->allowedRoles());

        $this->save($charlie, ['allowed_roles' => ['chores', 'director']])->assertSessionHasNoErrors();

        $charlie->refresh();
        $this->assertSame(['chores', 'director'], $charlie->allowedRoles());
        $this->assertSame('chores', $charlie->baseRole());

        // Admin access taken away again: back to Chores, not Teacher.
        $this->save($charlie->fresh(), ['allowed_roles' => ['chores'], 'confirm_remove_admin' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['chores'], $charlie->fresh()->allowedRoles());
    }

    public function test_a_director_with_nothing_underneath_does_not_gain_teacher_on_a_save(): void
    {
        $this->actingAs($this->owner)->get(route('staff.show', [$this->owner, 'tab' => 'details']))->assertOk()
            ->assertDontSee('data-classroom-box checked', false);

        $this->save($this->owner, ['allowed_roles' => ['director']])->assertSessionHasNoErrors();

        $this->assertSame(['director'], $this->owner->fresh()->allowedRoles());
    }

    public function test_removing_your_own_admin_access_lands_on_your_remaining_home(): void
    {
        $tess = $this->tess();
        $this->save($tess, ['classroom_teacher' => 1, 'allowed_roles' => ['director']]);
        $tess->refresh();

        $this->signIn($tess);
        $this->post(route('choose-role.store'), ['role' => 'director', 'password' => self::PASSWORD]);

        $this->save($tess, ['classroom_teacher' => 1, 'allowed_roles' => [], 'confirm_remove_admin' => 1], $tess)
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'Your admin access was removed. You’re now working as Teacher.');
        $this->assertSame('teacher', session(StaffRoles::SESSION_KEY));
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_removing_your_own_admin_access_in_settings_does_the_same(): void
    {
        $charlie = $this->tess(['name' => 'Chores Charlie (test)', 'login_type' => 'chores', 'classroom' => null, 'classrooms' => []]);
        $this->save($charlie, ['allowed_roles' => ['chores', 'director']]);
        $charlie->refresh();

        $this->signIn($charlie);
        $this->post(route('choose-role.store'), ['role' => 'director', 'password' => self::PASSWORD]);

        $this->post(route('settings.administrators.remove', $charlie), ['confirmed' => 1])
            ->assertRedirect(route('chores.index'))
            ->assertSessionHas('success', 'Your admin access was removed. You’re now working as Chores.');
        $this->assertSame(['chores'], $charlie->fresh()->allowedRoles());
    }
}
