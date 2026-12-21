<?php

namespace Tests\Feature;

use App\Models\LoginEvent;
use App\Models\User;
use App\Services\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * Permissions (Dec 2026): a role gives a starting set; the owner can allow
 * an extra one or remove one for a single person (Access tab), or change a
 * role's defaults (Settings › Roles & permissions). Director has everything;
 * owner-only permissions are never handed out. Test accounts only.
 */
class PermissionsTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeOutbound();
        config(['daycare.timesheet.clock.enabled' => false]);
        // Switched off by default since 22 Dec 2026; these test it switched on.
        config(['daycare.permissions.enabled' => true]);
        $this->owner = User::factory()->create(['name' => 'QA Owner', 'role' => 'admin', 'login_type' => 'director', 'job_role' => 'Director', 'must_change_password' => false]);
    }

    private function tess(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Teacher Tess (test)', 'role' => 'teacher', 'login_type' => null, 'job_role' => 'Assistant',
            'classroom' => 'Infant', 'classrooms' => ['Infant'], 'must_change_password' => false,
        ], $overrides));
    }

    private function charlie(): User
    {
        return User::factory()->create([
            'name' => 'Chores Charlie (test)', 'role' => 'teacher', 'login_type' => 'chores', 'job_role' => 'Assistant',
            'must_change_password' => false,
        ]);
    }

    private function setFor(User $who, array $permissions, ?User $by = null)
    {
        return $this->actingAs($by ?? $this->owner)->put(route('staff.permissions.update', $who), ['permissions' => $permissions]);
    }

    public function test_a_teacher_given_approve_leave_can_open_and_decide_leave(): void
    {
        $tess = $this->tess();
        $this->actingAs($tess)->get(route('leave.requests'))->assertForbidden();

        $this->setFor($tess, ['leave.approve' => 'allow'])->assertRedirect(route('staff.show', [$tess, 'tab' => 'access']));

        $this->actingAs($tess)->get(route('leave.requests'))->assertOk();
        // The link appears on her menu, under "Also".
        $this->actingAs($tess)->get(route('dashboard'))->assertOk()->assertSee('Leave requests');
        // Still only that: the rest of the office stays shut.
        $this->actingAs($tess)->get(route('staff.index'))->assertForbidden();
        $this->actingAs($tess)->get(route('timesheets.index'))->assertForbidden();
    }

    public function test_a_removed_permission_shuts_the_page_and_hides_the_link(): void
    {
        $tess = $this->tess();
        $this->actingAs($tess)->get(route('messages.index'))->assertOk();

        $this->setFor($tess, ['messages.send' => 'remove']);

        $this->actingAs($tess)->get(route('messages.index'))->assertForbidden();
        $this->actingAs($tess)->get(route('dashboard'))->assertOk()->assertDontSee(route('messages.index').'"', false);

        // Back to the role's default: open again.
        $this->setFor($tess, ['messages.send' => 'default']);
        $this->actingAs($tess)->get(route('messages.index'))->assertOk();
    }

    public function test_a_chores_worker_given_kitchen_gets_the_kitchen(): void
    {
        $charlie = $this->charlie();
        $this->actingAs($charlie)->get(route('kitchen.index'))->assertForbidden();

        $this->setFor($charlie, ['kitchen.use' => 'allow']);

        $this->actingAs($charlie)->get(route('kitchen.index'))->assertOk();
        $this->actingAs($charlie)->get(route('chores.index'))->assertOk()->assertSee(route('kitchen.index'), false);
        // Nothing else opened up.
        $this->actingAs($charlie)->get(route('children.index'))->assertForbidden();
    }

    public function test_owner_only_permissions_can_never_be_given(): void
    {
        $tess = $this->tess();

        $this->setFor($tess, ['staff.edit' => 'allow', 'settings.manage' => 'allow', 'payroll.run' => 'allow']);

        $this->assertSame(0, DB::table('user_permissions')->where('user_id', $tess->id)->count());
        $this->actingAs($tess)->put(route('staff.update', $this->owner), ['name' => 'x', 'email' => 'x@example.test'])->assertForbidden();
        $this->actingAs($tess)->get(route('settings.permissions'))->assertForbidden();
        $this->actingAs($tess)->get(route('payroll.index'))->assertForbidden();
    }

    public function test_any_admin_sets_permissions_but_a_teacher_cannot(): void
    {
        $office = User::factory()->create(['name' => 'Office Olive (test)', 'role' => 'admin', 'login_type' => 'office', 'job_role' => 'Office Manager', 'must_change_password' => false]);
        $tess = $this->tess();
        $tina = $this->tess(['name' => 'Teacher Tina (test)', 'email' => 'tina@example.test']);

        // An office admin can set a teacher's permissions and a role's defaults.
        $this->setFor($tess, ['leave.approve' => 'allow'], $office)->assertSessionHas('success');
        $this->actingAs($tess)->get(route('leave.requests'))->assertOk();
        $this->actingAs($office)->get(route('staff.show', [$tess, 'tab' => 'access']))->assertOk()
            ->assertSee('data-access-review', false)->assertDontSee('Only an administrator can change permissions');
        $this->actingAs($office)->put(route('settings.permissions.update'), ['role' => 'kitchen', 'permissions' => ['kitchen.use']])
            ->assertSessionHas('success');
        $this->assertSame(['kitchen.use'], Permissions::defaultsFor('kitchen'));

        // Still never the owner-only ones.
        $this->setFor($tess, ['staff.edit' => 'allow'], $office);
        $this->assertSame(0, DB::table('user_permissions')->where('permission', 'staff.edit')->count());

        // A teacher — even one given extras — cannot set anyone's.
        $this->actingAs($tess)->put(route('staff.permissions.update', $tina), ['permissions' => ['leave.approve' => 'allow']])->assertForbidden();
        $this->actingAs($tess)->put(route('settings.permissions.update'), ['role' => 'teacher', 'permissions' => []])->assertForbidden();
        $this->assertSame(0, DB::table('user_permissions')->where('user_id', $tina->id)->count());
    }

    public function test_an_admin_working_as_teacher_today_cannot_set_permissions(): void
    {
        $tess = $this->tess();
        $amy = User::factory()->create(['name' => 'Admin Amy (test)', 'role' => 'admin', 'login_type' => 'director', 'base_role' => 'teacher', 'allowed_roles' => ['teacher', 'director'], 'job_role' => 'Assistant', 'must_change_password' => false]);

        $this->actingAs($amy)->withSession([\App\Services\StaffRoles::SESSION_KEY => 'teacher'])
            ->put(route('staff.permissions.update', $tess), ['permissions' => ['leave.approve' => 'allow']])->assertForbidden();
        $this->assertSame(0, DB::table('user_permissions')->count());
    }

    public function test_director_keeps_everything_whatever_is_removed(): void
    {
        DB::table('user_permissions')->insert(['user_id' => $this->owner->id, 'permission' => 'messages.send', 'effect' => 'remove', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->owner)->get(route('messages.index'))->assertOk();
        $this->assertTrue(Permissions::has($this->owner, 'messages.send', 'director'));
    }

    public function test_changing_a_role_default_moves_everyone_in_it_and_can_be_put_back(): void
    {
        $tess = $this->tess();
        $tina = $this->tess(['name' => 'Teacher Tina (test)', 'email' => 'tina@example.test']);

        $without = array_values(array_diff(Permissions::builtInDefaults('teacher'), ['reports.view']));
        $this->actingAs($this->owner)->put(route('settings.permissions.update'), ['role' => 'teacher', 'permissions' => $without])
            ->assertRedirect(route('settings.permissions'))->assertSessionHas('success');
        // Allowed for Tina once the role no longer gives it (while it did,
        // "allow" changed nothing and wasn't stored).
        $this->setFor($tina, ['reports.view' => 'allow']);

        $this->actingAs($tess)->get(route('reports.index'))->assertForbidden();
        // Tina's own change wins over the role.
        $this->actingAs($tina)->get(route('reports.index'))->assertOk();
        $this->assertSame(1, DB::table('activity_log')->where('event', 'role_perms_changed')->count());

        $this->actingAs($this->owner)->put(route('settings.permissions.update'), ['role' => 'teacher', 'reset' => 1]);
        $this->assertSame(Permissions::builtInDefaults('teacher'), Permissions::defaultsFor('teacher'));
        $this->actingAs($tess)->get(route('reports.index'))->assertOk();
    }

    public function test_a_change_is_audited_and_shown_on_the_access_tab(): void
    {
        $tess = $this->tess();

        $this->setFor($tess, ['leave.approve' => 'allow', 'messages.send' => 'remove'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '+ Approve leave') && str_contains($m, '− Messages'));

        $this->assertSame(1, DB::table('activity_log')->where('event', 'perms_changed')->where('subject_id', $tess->id)->count());
        $this->assertSame(1, LoginEvent::where('user_id', $tess->id)->where('outcome', LoginEvent::PERMISSIONS_CHANGED)->where('by_user_id', $this->owner->id)->count());

        $this->actingAs($this->owner)->get(route('staff.show', [$tess, 'tab' => 'access']))->assertOk()
            ->assertSee('data-access-table', false)
            ->assertSee('Permissions changed')
            ->assertSee('Approve leave');
        $this->actingAs($this->owner)->get(route('settings.permissions'))->assertOk()
            ->assertSee('data-permission-matrix', false)
            ->assertSee('Owner only');
    }

    public function test_settings_lists_the_accounts_and_sets_one_persons_permissions(): void
    {
        $tess = $this->tess();
        $parent = User::factory()->create(['name' => 'Parent Pat (test)', 'role' => 'parent', 'must_change_password' => false]);

        $this->actingAs($this->owner)->get(route('settings.permissions'))->assertOk()
            ->assertSee('data-accounts', false)
            ->assertSee('Teacher Tess (test)')
            ->assertSee(route('settings.permissions.person', $tess), false)
            ->assertDontSee('Parent Pat (test)');

        $this->actingAs($this->owner)->get(route('settings.permissions.person', $tess))->assertOk()
            ->assertSee('data-access-table', false)
            ->assertSee('name="back" value="settings"', false);
        $this->actingAs($this->owner)->get(route('settings.permissions.person', $parent))->assertNotFound();

        // Saved from Settings, back to Settings.
        $this->actingAs($this->owner)->put(route('staff.permissions.update', $tess), ['back' => 'settings', 'permissions' => ['leave.approve' => 'allow']])
            ->assertRedirect(route('settings.permissions.person', $tess));
        $this->actingAs($tess)->get(route('leave.requests'))->assertOk();
        $this->actingAs($this->owner)->get(route('settings.permissions'))->assertSee('1 change of their own');

        // A teacher cannot open either Settings page.
        $this->actingAs($tess)->get(route('settings.permissions.person', $tess))->assertForbidden();
    }

    public function test_the_role_table_shows_only_the_teacher_column(): void
    {
        // Jordan, 22 Dec 2026: the Chores and Kitchen columns were taken off.
        $this->actingAs($this->owner)->get(route('settings.permissions'))->assertOk()
            ->assertSee('data-role-column="teacher"', false)
            ->assertSee('data-perm-box="teacher.leave.approve"', false)
            ->assertDontSee('data-role-column="chores"', false)
            ->assertDontSee('data-role-column="kitchen"', false)
            ->assertDontSee('data-perm-box="chores.', false)
            ->assertDontSee('data-save-role="kitchen"', false);

        // Their workers keep what the roles give.
        $charlie = $this->charlie();
        $this->actingAs($charlie)->get(route('chores.index'))->assertOk();
    }

    public function test_a_permission_row_never_opens_anything_to_a_non_staff_account(): void
    {
        $parent = User::factory()->create(['name' => 'Parent Pat (test)', 'role' => 'parent', 'must_change_password' => false]);
        DB::table('user_permissions')->insert(['user_id' => $parent->id, 'permission' => 'leave.approve', 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($parent)->get(route('leave.requests'))->assertForbidden();
        $this->actingAs($parent)->get(route('check-in.index'))->assertForbidden();
    }

    public function test_a_classroom_teacher_with_director_gets_permissions_only_as_teacher(): void
    {
        // An admin account working as Teacher today is limited like any teacher.
        $tess = $this->tess(['role' => 'admin', 'login_type' => 'director', 'base_role' => 'teacher', 'allowed_roles' => ['teacher', 'director']]);
        $this->assertTrue(Permissions::has($tess, 'staff.view', 'director'));
        $this->assertFalse(Permissions::has($tess, 'staff.view', 'teacher'));
        $this->assertFalse(Permissions::has($tess, 'staff.edit', 'teacher'));
    }
}
