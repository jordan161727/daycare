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
 * QA on the per-person permissions screen (19 Dec 2026):
 * /settings/permissions/{staff}, saved to PUT /staff/{staff}/permissions.
 *  1. Only choices that change something are offered or stored.
 *  2. A bad value, an unknown key or a Director-only key is a 422, and
 *     nothing is stored.
 *  4. The "can do X of 20" count.
 *  5. A message after saving. 6. Times named as the center's.
 *  7. A saved change opens or shuts the page on the person's next request.
 * Test accounts only.
 */
class PermissionOverridesQaTest extends TestCase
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
        static $n = 0;
        $n++;

        return User::factory()->create(array_merge([
            'name' => 'Teacher Tess (test)', 'email' => "tess{$n}@example.test", 'role' => 'teacher', 'login_type' => null,
            'job_role' => 'Assistant', 'classroom' => 'Infant', 'classrooms' => ['Infant'], 'must_change_password' => false,
        ], $overrides));
    }

    private function save(User $who, array $permissions, array $extra = [])
    {
        return $this->actingAs($this->owner)->put(route('staff.permissions.update', $who), array_merge(['permissions' => $permissions], $extra));
    }

    /** The <select> for one permission on the person's page. */
    private function selectFor(string $html, string $key): string
    {
        $this->assertSame(1, preg_match('#<select[^>]*data-access-select="'.preg_quote($key, '#').'"[^>]*>(.*?)</select>#s', $html, $m), "No select for $key");

        return $m[1];
    }

    // ---- 1. No-op overrides

    public function test_each_row_offers_only_the_choices_that_change_something(): void
    {
        $tess = $this->tess();
        $html = $this->actingAs($this->owner)->get(route('settings.permissions.person', $tess))->assertOk()->getContent();

        // Teacher gives View children: Same as role (yes) or Removed, never Allowed.
        $view = $this->selectFor($html, 'children.view');
        $this->assertStringContainsString('Same as role (yes)', $view);
        $this->assertStringContainsString('value="remove"', $view);
        $this->assertStringNotContainsString('value="allow"', $view);

        // Teacher doesn't give Withdraw…: Same as role (no) or Allowed, never Removed.
        $status = $this->selectFor($html, 'children.status');
        $this->assertStringContainsString('Same as role (no)', $status);
        $this->assertStringContainsString('value="allow"', $status);
        $this->assertStringNotContainsString('value="remove"', $status);

        // Director-only rows still have no select at all.
        $this->assertStringNotContainsString('data-access-select="staff.edit"', $html);
        $this->assertStringNotContainsString('name="permissions[payroll.run]"', $html);
    }

    public function test_someone_in_two_roles_gets_both_choices_where_the_roles_differ(): void
    {
        $both = $this->tess(['allowed_roles' => ['teacher', 'chores']]);

        // Teacher gives View children, Chores doesn't: both changes mean something.
        $this->assertSame(['allow', 'remove'], Permissions::choices($both, 'children.view'));
        // Both give Messages: only Removed.
        $this->assertSame(['remove'], Permissions::choices($both, 'messages.send'));
        $this->assertSame([], Permissions::choices($both, 'staff.edit'));
    }

    public function test_a_no_op_override_is_not_stored_counted_or_logged(): void
    {
        $tess = $this->tess();

        $this->save($tess, ['children.view' => 'allow', 'children.status' => 'remove'], ['back' => 'settings'])
            ->assertRedirect(route('settings.permissions.person', $tess))
            ->assertSessionHas('success', 'Nothing changed.');

        $this->assertSame(0, DB::table('user_permissions')->count());
        $this->assertSame(0, DB::table('activity_log')->where('event', 'perms_changed')->count());
        $this->assertSame(0, LoginEvent::where('outcome', LoginEvent::PERMISSIONS_CHANGED)->count());
    }

    public function test_a_stored_change_that_now_changes_nothing_shows_as_same_as_role_and_is_tidied_quietly(): void
    {
        $tess = $this->tess();
        // From before the no-op rule: "allow" on something Teacher gives.
        DB::table('user_permissions')->insert(['user_id' => $tess->id, 'permission' => 'children.view', 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame('default', Permissions::accessFor($tess, $this->owner)['own']['children.view']);

        $this->save($tess, ['children.view' => 'default'])->assertSessionHas('success', 'Nothing changed.');
        $this->assertSame(0, DB::table('user_permissions')->count());
    }

    public function test_a_real_change_and_going_back_to_the_role_still_work(): void
    {
        $tess = $this->tess();

        $this->save($tess, ['children.status' => 'allow', 'messages.send' => 'remove'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '+ Withdraw, re-enroll & move rooms') && str_contains($m, '− Messages'));
        $this->assertSame(['children.status' => 'allow', 'messages.send' => 'remove'], Permissions::overridesFor($tess->fresh()));

        $this->save($tess, ['children.status' => 'default', 'messages.send' => 'default'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '↺ Withdraw, re-enroll & move rooms (back to role default)') && str_contains($m, '↺ Messages (back to role default)'));
        $this->assertSame(0, DB::table('user_permissions')->count());
        $this->assertSame(2, DB::table('activity_log')->where('event', 'perms_changed')->count());
    }

    // ---- 2. Invalid input

    public function test_a_value_off_the_list_is_a_422_and_nothing_is_stored(): void
    {
        $tess = $this->tess();

        $this->actingAs($this->owner)->putJson(route('staff.permissions.update', $tess), ['permissions' => ['schedule.build' => 'bogus', 'leave.approve' => 'allow']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['permissions.schedule.build']);

        // All or nothing: the good line beside it wasn't saved either.
        $this->assertSame(0, DB::table('user_permissions')->count());
        $this->assertSame(0, DB::table('activity_log')->where('event', 'perms_changed')->count());
    }

    public function test_director_only_and_unknown_keys_are_a_422_and_never_stored(): void
    {
        $tess = $this->tess();

        foreach (['staff.edit', 'payroll.run', 'settings.manage', 'payroll.view', 'settings.edit', 'nope'] as $key) {
            $this->actingAs($this->owner)->putJson(route('staff.permissions.update', $tess), ['permissions' => [$key => 'allow']])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['permissions.'.$key]);
        }

        $this->assertSame(0, DB::table('user_permissions')->count());
        $this->assertSame(0, LoginEvent::where('outcome', LoginEvent::PERMISSIONS_CHANGED)->count());
        $this->actingAs($tess)->get(route('payroll.index'))->assertForbidden();
        // Even written straight into the table, a Director-only row gives nothing.
        DB::table('user_permissions')->insert(['user_id' => $tess->id, 'permission' => 'staff.edit', 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse(Permissions::has($tess, 'staff.edit', 'teacher'));
    }

    public function test_the_page_shows_the_errors_after_a_bad_save(): void
    {
        $tess = $this->tess();
        $page = route('settings.permissions.person', $tess);

        $this->actingAs($this->owner)->from($page)
            ->put(route('staff.permissions.update', $tess), ['back' => 'settings', 'permissions' => ['staff.edit' => 'allow']])
            ->assertRedirect($page)
            ->assertSessionHasErrors('permissions.staff.edit');

        $this->actingAs($this->owner)->get($page)->assertOk()
            ->assertSee('data-access-errors', false)
            ->assertSee('Nothing was saved.')
            ->assertSee('Edit staff, passwords &amp; roles is Director only', false);
    }

    // ---- 4. The count

    public function test_the_count_follows_allowed_and_removed(): void
    {
        $this->assertCount(20, Permissions::grantableKeys());
        $this->assertCount(10, Permissions::defaultsFor('teacher'));

        $cases = [
            '11 of 20' => ['leave.approve' => 'allow'],
            '10 of 20' => ['leave.approve' => 'allow', 'messages.send' => 'remove'],
            '9 of 20' => ['messages.send' => 'remove'],
        ];
        foreach ($cases as $expected => $permissions) {
            $tess = $this->tess();
            $this->save($tess, $permissions);

            $this->actingAs($this->owner)->get(route('settings.permissions.person', $tess))->assertOk()
                ->assertSee('can do '.$expected.' —', false);
            $this->assertCount((int) $expected, Permissions::effective($tess->fresh(), 'teacher'));
        }
    }

    // ---- 5 & 6. Feedback and times

    public function test_saving_says_so_and_times_are_named_as_the_centers(): void
    {
        $tess = $this->tess(['name' => 'Alana Fig (test)']);

        $this->save($tess, ['leave.approve' => 'allow'], ['back' => 'settings']);

        $this->actingAs($this->owner)->get(route('settings.permissions.person', $tess))->assertOk()
            ->assertSee('data-flash', false)
            ->assertSee('Permissions saved for Alana Fig (test)')
            ->assertSee('href="#access-changes"', false)
            ->assertSee('id="access-changes"', false)
            ->assertSee('center time (', false);

        $this->assertSame('America/New_York', \App\Services\CentreSettings::timezone());
        $when = LoginEvent::where('user_id', $tess->id)->latest('id')->first()->created_at->timezone('America/New_York');
        $this->actingAs($this->owner)->get(route('settings.permissions.person', $tess))
            ->assertSee($when->format('M j, Y g:i A T'));
    }

    // ---- 7. The next request

    public function test_a_saved_change_takes_effect_on_the_persons_next_request(): void
    {
        $tess = $this->tess();
        $this->actingAs($tess)->get(route('messages.index'))->assertOk();
        $this->actingAs($tess)->get(route('children.create'))->assertForbidden();
        $this->actingAs($tess)->get(route('children.import.form'))->assertForbidden();

        $this->save($tess, ['messages.send' => 'remove', 'children.enroll' => 'allow'], ['back' => 'settings'])->assertSessionHasNoErrors();

        // Messages shut: the page and its endpoints.
        $this->actingAs($tess)->get(route('messages.index'))->assertForbidden();
        $this->actingAs($tess)->getJson(route('messages.check'))->assertForbidden();
        $this->actingAs($tess)->post(route('messages.store'), ['body' => 'hello'])->assertForbidden();
        // Enroll & import open.
        $this->actingAs($tess)->get(route('children.create'))->assertOk();
        $this->actingAs($tess)->get(route('children.import.form'))->assertOk();
    }
}
