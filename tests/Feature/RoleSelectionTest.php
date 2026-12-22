<?php

namespace Tests\Feature;

use App\Models\Chore;
use App\Models\FridgeLog;
use App\Models\KitchenMeal;
use App\Models\KitchenStockItem;
use App\Models\RoleLog;
use App\Models\User;
use App\Services\StaffRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * Teacher sign-in with role selection (Dec 2026): allowed roles, the picker,
 * the workspace guard on every route, the top bar, role_logs and the
 * Kitchen page. Test accounts only, made here; password "password".
 */
class RoleSelectionTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeOutbound();
        config(['daycare.timesheet.clock.enabled' => false]);
    }

    private function staff(string $email, array $attrs = [], ?array $roles = null): User
    {
        $user = User::factory()->create($attrs + ['email' => $email, 'must_change_password' => false, 'role' => 'teacher', 'classroom' => 'Toddler']);
        if ($roles !== null) {
            $user->forceFill(['allowed_roles' => $roles])->save();
        }

        return $user->fresh();
    }

    private function signIn(User $user, string $password = 'password')
    {
        return $this->from(route('login'))->post(route('login.store'), ['email' => $user->email, 'password' => $password]);
    }

    private function director(): User
    {
        return $this->staff('qa.director@example.test', ['role' => 'admin', 'login_type' => 'director', 'classroom' => null]);
    }

    /* ---- signing in ---- */

    public function test_a_wrong_password_is_refused(): void
    {
        $this->signIn($this->staff('qa.t@example.test'), 'wrong-password')
            ->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(0, RoleLog::count());
    }

    public function test_one_role_skips_the_picker_and_lands_on_its_page(): void
    {
        $cook = $this->staff('qa.cook@example.test', ['login_type' => 'kitchen', 'classroom' => null]);

        $this->signIn($cook)->assertRedirect(route('kitchen.index'));
        $this->assertSame('kitchen', session(StaffRoles::SESSION_KEY));
        $this->assertDatabaseHas('role_logs', ['staff_id' => $cook->id, 'role' => 'kitchen', 'ended_at' => null]);
        $this->get(route('kitchen.index'))->assertOk()->assertSee('Meals and snacks');

        $this->post(route('logout'));
        $teacher = $this->staff('qa.teach@example.test');
        $this->signIn($teacher)->assertRedirect(route('dashboard'));
        $this->assertSame('teacher', session(StaffRoles::SESSION_KEY));
    }

    public function test_more_than_one_role_goes_to_the_picker_which_lists_only_those(): void
    {
        $both = $this->staff('qa.both@example.test', [], ['chores']);

        $this->signIn($both)->assertRedirect(route('choose-role'));
        $this->assertNull(session(StaffRoles::SESSION_KEY));
        $this->assertSame(0, RoleLog::count(), 'nothing logged until a role is picked');

        $html = $this->get(route('choose-role'))->assertOk()->assertSee('Choose today\'s role', false)->getContent();
        $this->assertStringContainsString('data-role-option="teacher"', $html);
        $this->assertStringContainsString('data-role-option="chores"', $html);
        $this->assertStringNotContainsString('data-role-option="kitchen"', $html);
        $this->assertStringNotContainsString('data-role-option="director"', $html);

        // Every other page waits for the choice; a post is refused.
        $this->get(route('dashboard'))->assertRedirect(route('choose-role'));
        $this->postJson(route('messages.store'), ['to' => 'everyone', 'body' => 'x'])->assertForbidden();

        $this->post(route('choose-role.store'), ['role' => 'chores'])->assertRedirect(route('chores.index'));
        $this->assertSame('chores', session(StaffRoles::SESSION_KEY));
    }

    public function test_the_picker_preselects_the_role_used_last_time(): void
    {
        $both = $this->staff('qa.both@example.test', [], ['chores']);
        RoleLog::create(['staff_id' => $both->id, 'role' => 'chores', 'started_at' => now()->subDay(), 'ended_at' => now()->subDay()->addHours(8)]);

        $this->signIn($both);
        $this->get(route('choose-role'))->assertOk()->assertSee("role: 'chores'", false);
    }

    public function test_a_role_not_on_the_account_is_refused(): void
    {
        $both = $this->staff('qa.both@example.test', [], ['chores']);
        $this->signIn($both);

        foreach (['kitchen', 'director', 'admin', ''] as $role) {
            $this->post(route('choose-role.store'), ['role' => $role, 'password' => 'password'])->assertSessionHasErrors('role');
        }
        $this->assertNull(session(StaffRoles::SESSION_KEY));
        $this->assertSame(0, RoleLog::count());
    }

    public function test_director_needs_the_password_again(): void
    {
        $director = $this->staff('qa.dir2@example.test', ['role' => 'admin', 'login_type' => 'director'], ['director', 'kitchen']);
        $this->signIn($director)->assertRedirect(route('choose-role'));

        $this->post(route('choose-role.store'), ['role' => 'director'])->assertSessionHasErrors('password');
        $this->post(route('choose-role.store'), ['role' => 'director', 'password' => 'not-it'])->assertSessionHasErrors('password');
        $this->assertNull(session(StaffRoles::SESSION_KEY));

        $this->post(route('choose-role.store'), ['role' => 'director', 'password' => 'password'])->assertRedirect(route('dashboard'));
        $this->assertSame('director', session(StaffRoles::SESSION_KEY));
        $this->get(route('staff.index'))->assertOk();

        // Kitchen needs no password.
        $this->post(route('choose-role.store'), ['role' => 'kitchen'])->assertRedirect(route('kitchen.index'));
    }

    public function test_director_is_never_offered_to_a_teacher_account_even_if_stored(): void
    {
        $teacher = $this->staff('qa.sneak@example.test', [], ['director']);

        $this->assertSame(['teacher'], $teacher->allowedRoles());
        $this->signIn($teacher)->assertRedirect(route('dashboard'));
        $this->get(route('staff.index'))->assertForbidden();
    }

    /* ---- the guard ---- */

    public function test_chores_is_refused_the_director_pages_and_the_kitchen(): void
    {
        $this->signIn($this->staff('qa.chores@example.test', ['login_type' => 'chores', 'classroom' => null]));

        foreach (['/dashboard', '/staff', '/staff/export', '/reports', '/settings', '/settings/children', '/kitchen', '/children', '/calendar', '/attendance', '/floor-plan'] as $url) {
            $this->get($url)->assertForbidden();
        }
        // Its own: chores, Teacher Attendance, the schedule, messages.
        foreach (['/chores', '/check-in', '/staff-schedule', '/messages'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_kitchen_is_refused_chores_actions_and_the_director_pages(): void
    {
        $chore = Chore::create(['name' => 'QA wipe tables', 'active' => true]);
        $this->signIn($this->staff('qa.cook@example.test', ['login_type' => 'kitchen', 'classroom' => null]));

        $this->get('/chores')->assertForbidden();
        $this->post(route('chores.toggle', $chore))->assertForbidden();
        $this->post(route('chores.store'), ['name' => 'QA new'])->assertForbidden();
        $this->delete(route('chores.destroy', $chore))->assertForbidden();
        foreach (['/dashboard', '/staff', '/staff/export', '/reports', '/settings', '/children', '/calendar', '/attendance', '/floor-plan', '/check-in'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->postJson(route('check-in.store'), ['child_id' => 1, 'session' => 'FULL', 'health_code' => 0])->assertForbidden();

        $this->get('/kitchen')->assertOk();
        $this->get('/messages')->assertOk();
        $this->assertSame(1, Chore::count());
    }

    public function test_the_role_comes_from_the_server_never_the_browser(): void
    {
        $both = $this->staff('qa.both@example.test', [], ['chores']);
        $this->signIn($both);
        $this->post(route('choose-role.store'), ['role' => 'chores']);

        // A role the account does not have, written into the session: ignored.
        $this->withSession([StaffRoles::SESSION_KEY => 'director'])->get('/staff')->assertRedirect(route('choose-role'));
        $this->withSession([StaffRoles::SESSION_KEY => 'kitchen'])->get('/kitchen')->assertRedirect(route('choose-role'));

        // A hidden field on any form: ignored.
        $this->withSession([StaffRoles::SESSION_KEY => 'chores'])->post(route('chores.store'), ['name' => 'x', 'active_role' => 'director', 'role' => 'director'])->assertForbidden();

        // A role taken away on the Staff page is gone at the next click.
        $both->forceFill(['allowed_roles' => []])->save();
        // (A real request reloads the account; a test keeps the signed-in object, so refresh it.)
        $this->actingAs($both->fresh())->withSession([StaffRoles::SESSION_KEY => 'chores'])->get('/chores');
        $this->assertSame('teacher', session(StaffRoles::SESSION_KEY), 'one role left: put in it');
    }

    /* ---- switching and signing out ---- */

    public function test_switching_role_closes_the_last_log_row_and_opens_another(): void
    {
        $both = $this->staff('qa.both@example.test', [], ['chores']);
        $this->signIn($both);
        $this->post(route('choose-role.store'), ['role' => 'teacher']);
        $first = RoleLog::sole();
        $this->assertNull($first->ended_at);

        $this->travel(2)->hours();
        $this->get(route('dashboard'))->assertOk()->assertSee('data-switch-role', false)
            ->assertDontSee('data-role-label', false);
        $this->get(route('choose-role'))->assertOk()->assertSee('now');
        $this->post(route('choose-role.store'), ['role' => 'chores'])->assertRedirect(route('chores.index'));
        $this->assertAuthenticatedAs($both, 'web');

        $this->assertNotNull($first->fresh()->ended_at);
        $this->assertSame(2, RoleLog::count());
        $second = RoleLog::latest('id')->first();
        $this->assertSame('chores', $second->role);
        $this->assertNull($second->ended_at);
    }

    public function test_log_out_ends_the_role_and_the_session(): void
    {
        $cook = $this->staff('qa.cook@example.test', ['login_type' => 'kitchen', 'classroom' => null]);
        $this->signIn($cook);

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNull(session(StaffRoles::SESSION_KEY));
        $this->assertNotNull(RoleLog::sole()->ended_at);

        foreach (['/kitchen', '/dashboard', '/chores', '/staff', '/choose-role'] as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
    }

    /* ---- the conversion and the Staff form ---- */

    public function test_allowed_roles_hold_only_chores_kitchen_and_director(): void
    {
        $teacher = $this->staff('a@example.test');
        $cook = $this->staff('b@example.test', ['login_type' => 'kitchen']);
        $helper = $this->staff('c@example.test', ['login_type' => 'chores']);
        $director = $this->staff('d@example.test', ['role' => 'admin', 'login_type' => 'director']);
        $office = $this->staff('e@example.test', ['role' => 'admin', 'job_role' => 'Administrator']);
        // Last round's form: a Kitchen account ticked "teacher" too, a teacher ticked chores.
        $both = $this->staff('f@example.test', ['login_type' => 'kitchen']);
        User::query()->update(['allowed_roles' => null]);
        User::query()->whereKey($both->id)->update(['allowed_roles' => json_encode(['kitchen', 'teacher'])]);
        User::query()->whereKey($teacher->id)->update(['allowed_roles' => json_encode(['teacher', 'chores'])]);

        $this->assertSame(6, StaffRoles::backfill());

        $this->assertSame(['chores'], $teacher->fresh()->allowed_roles, 'teacher is the base, not a stored role');
        $this->assertSame(['teacher', 'chores'], $teacher->fresh()->allowedRoles());
        $this->assertSame(['kitchen'], $cook->fresh()->allowed_roles);
        $this->assertSame(['chores'], $helper->fresh()->allowed_roles);
        $this->assertSame(['director'], $director->fresh()->allowed_roles);
        $this->assertSame(['director'], $office->fresh()->allowed_roles, 'administrators keep full access');
        $this->assertSame(['kitchen'], $both->fresh()->allowed_roles);
        $this->assertNull($both->fresh()->login_type, 'a Kitchen account that also taught is a classroom teacher now');
        $this->assertSame(['teacher', 'kitchen'], $both->fresh()->allowedRoles());
        $this->assertSame(0, StaffRoles::backfill(), 'run again: nothing left to change');

        foreach (User::all() as $user) {
            $this->assertSame([], array_diff($user->allowed_roles, StaffRoles::WORKSPACES));
        }
    }

    public function test_allowed_roles_follow_the_account_however_it_changes(): void
    {
        $owner = $this->director();
        $other = $this->staff('qa.other.dir@example.test', ['role' => 'admin', 'login_type' => 'director', 'classroom' => null]);

        // Settings › Administrators takes admin access away: director goes with it.
        $this->actingAs($owner)->post(route('settings.administrators.remove', $other), ['confirmed' => 1]);
        $this->assertSame('teacher', $other->fresh()->role);
        $this->assertSame([], $other->fresh()->allowed_roles);
        $this->assertSame(['teacher'], $other->fresh()->allowedRoles());
    }

    public function test_the_staff_form_sets_classroom_chores_kitchen_and_director(): void
    {
        $owner = $this->director();
        $teacher = $this->staff('qa.extra@example.test');
        $put = fn (User $by, User $who, array $fields) => $this->actingAs($by)->put(route('staff.update', $who), ['name' => $who->name, 'email' => $who->email, 'allowed_roles_sent' => 1] + $fields);

        $page = $this->actingAs($owner)->get(route('staff.show', [$teacher, 'tab' => 'details']))->assertOk()->getContent();
        // The boxes left the form on 23 Dec 2026 (the Role decides); the
        // save below still takes them from an older form.
        $this->assertStringNotContainsString('data-allowed-roles', $page);
        $this->assertStringContainsString('data-job-role', $page);
        $this->assertStringNotContainsString('data-login-type-select', $page, 'the old single Login type is gone');
        $this->assertStringNotContainsString('name="allowed_roles[]" value="teacher"', $page);

        // Classroom teacher who also does chores and kitchen.
        $put($owner, $teacher, ['classroom_teacher' => 1, 'allowed_roles' => ['chores', 'kitchen']])->assertSessionHasNoErrors();
        $this->assertSame(['chores', 'kitchen'], $teacher->fresh()->allowed_roles);
        $this->assertSame(['teacher', 'chores', 'kitchen'], $teacher->fresh()->allowedRoles());
        $this->assertDatabaseHas('activity_log', ['event' => 'roles_changed', 'subject_id' => $teacher->id]);

        // Kitchen only: no classroom.
        $put($owner, $teacher, ['allowed_roles' => ['kitchen']])->assertSessionHasNoErrors();
        $this->assertSame('kitchen', $teacher->fresh()->login_type);
        $this->assertSame(['kitchen'], $teacher->fresh()->allowedRoles());

        // Nothing at all: refused, nothing saved.
        $put($owner, $teacher, ['allowed_roles' => []])->assertSessionHasErrors('allowed_roles');
        $this->assertSame(['kitchen'], $teacher->fresh()->allowedRoles());

        // "teacher" is not a value the list takes.
        $put($owner, $teacher, ['classroom_teacher' => 1, 'allowed_roles' => ['teacher']])->assertSessionHasErrors('allowed_roles.0');

        // The director ticks Director: an admin account.
        $put($owner, $teacher, ['director_shown' => 1, 'allowed_roles' => ['director', 'kitchen']])->assertSessionHasNoErrors();
        $this->assertTrue($teacher->fresh()->isAdmin());
        $this->assertSame(['kitchen', 'director'], $teacher->fresh()->allowed_roles);

        // Unticking it asks first, then removes admin access.
        $put($owner, $teacher, ['director_shown' => 1, 'classroom_teacher' => 1, 'allowed_roles' => []])->assertSessionHasErrors('login_type');
        $this->assertTrue($teacher->fresh()->isAdmin());
        $put($owner, $teacher, ['director_shown' => 1, 'classroom_teacher' => 1, 'allowed_roles' => [], 'confirm_remove_admin' => 1])->assertSessionHasNoErrors();
        $this->assertFalse($teacher->fresh()->isAdmin());
        $this->assertSame(['teacher'], $teacher->fresh()->allowedRoles());
    }

    public function test_only_the_director_gives_or_takes_director_and_only_admins_edit_roles(): void
    {
        $this->director();
        $office = $this->staff('qa.office@example.test', ['role' => 'admin', 'job_role' => 'Administrator', 'classroom' => null]);
        $admin2 = $this->staff('qa.admin2@example.test', ['role' => 'admin', 'job_role' => 'Administrator', 'classroom' => null]);
        $teacher = $this->staff('qa.extra@example.test');
        $put = fn (User $by, User $who, array $fields) => $this->actingAs($by)->put(route('staff.update', $who), ['name' => $who->name, 'email' => $who->email, 'allowed_roles_sent' => 1] + $fields);

        // An office admin's form has no Director box…
        $this->assertStringNotContainsString('value="director" data-director-box', $this->actingAs($office)->get(route('staff.show', [$teacher, 'tab' => 'details']))->getContent());
        // …and a forged one is refused on the server.
        $put($office, $teacher, ['director_shown' => 1, 'classroom_teacher' => 1, 'allowed_roles' => ['director']])->assertSessionHasErrors('allowed_roles.0');
        $this->assertFalse($teacher->fresh()->isAdmin());
        // Without the box, an office admin's save keeps an admin an admin.
        $put($office, $admin2, ['classroom_teacher' => 1, 'allowed_roles' => ['kitchen']])->assertSessionHasNoErrors();
        $this->assertTrue($admin2->fresh()->isAdmin());
        $this->assertSame(['kitchen', 'director'], $admin2->fresh()->allowed_roles);
        // Forging the box to take admin away is refused too.
        $put($office, $admin2, ['director_shown' => 1, 'classroom_teacher' => 1, 'allowed_roles' => [], 'confirm_remove_admin' => 1])->assertSessionHasErrors('login_type');
        $this->assertTrue($admin2->fresh()->isAdmin());

        // An office admin may still set a teacher's chores and kitchen.
        $put($office, $teacher, ['classroom_teacher' => 1, 'allowed_roles' => ['chores']])->assertSessionHasNoErrors();
        $this->assertSame(['teacher', 'chores'], $teacher->fresh()->allowedRoles());

        // Nobody else edits roles: a teacher, a chores or a kitchen account.
        $cook = $this->staff('qa.cook@example.test', ['login_type' => 'kitchen', 'classroom' => null]);
        foreach ([$teacher, $cook] as $who) {
            $put($who, $teacher, ['classroom_teacher' => 1, 'allowed_roles' => ['kitchen', 'director'], 'director_shown' => 1])->assertForbidden();
            $this->actingAs($who)->put(route('teachers.update', $teacher), ['name' => $teacher->name, 'email' => $teacher->email, 'allowed_roles_sent' => 1, 'allowed_roles' => ['kitchen']])->assertForbidden();
        }
        $this->assertSame(['teacher', 'chores'], $teacher->fresh()->allowedRoles());
    }
    /* ---- the Kitchen page ---- */

    public function test_the_kitchen_page_keeps_meals_fridge_readings_and_stock(): void
    {
        $this->signIn($this->staff('qa.cook@example.test', ['login_type' => 'kitchen', 'classroom' => null]));

        $this->put(route('kitchen.meals.update', 'lunch'), ['menu' => 'Pasta and peas'])->assertRedirect();
        $this->post(route('kitchen.meals.served', 'lunch'))->assertRedirect();
        $lunch = KitchenMeal::where('slot', 'lunch')->sole();
        $this->assertSame('Pasta and peas', $lunch->menu);
        $this->assertNotNull($lunch->served_at);

        $this->post(route('kitchen.fridge.store'), ['fridge' => 'Fridge', 'temperature' => '38'])->assertSessionHas('success');
        $this->post(route('kitchen.fridge.store'), ['fridge' => 'Fridge', 'temperature' => '45.5'])->assertSessionHas('warning');
        $this->assertTrue(FridgeLog::where('temperature', 45.5)->sole()->isOutOfRange());

        $this->post(route('kitchen.stock.store'), ['name' => 'Whole milk', 'quantity' => '4 gallons']);
        $milk = KitchenStockItem::sole();
        $this->patch(route('kitchen.stock.update', $milk), ['running_low' => 1]);
        $this->assertTrue($milk->fresh()->running_low);

        $this->get(route('kitchen.index'))->assertOk()
            ->assertSee('Pasta and peas')->assertSee('45.5°F')->assertSee('too warm')->assertSee('Whole milk')->assertSee('Running low');

        $this->delete(route('kitchen.stock.destroy', $milk))->assertRedirect();
        $this->assertSame(0, KitchenStockItem::count());

        // The old address still works.
        $this->get('/kitchen-list')->assertRedirect(route('kitchen.index'));
    }

    public function test_a_teacher_reads_the_kitchen_page_but_cannot_change_it(): void
    {
        $this->signIn($this->staff('qa.teach@example.test'));

        $this->get(route('kitchen.index'))->assertOk()->assertDontSee('data-stock-add', false);
        $this->put(route('kitchen.meals.update', 'lunch'), ['menu' => 'x'])->assertForbidden();
        $this->post(route('kitchen.fridge.store'), ['fridge' => 'Fridge', 'temperature' => 38])->assertForbidden();
        $this->post(route('kitchen.stock.store'), ['name' => 'x'])->assertForbidden();
        $this->assertSame(0, KitchenMeal::count() + FridgeLog::count() + KitchenStockItem::count());
    }
}
