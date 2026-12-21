<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\Chore;
use App\Models\FridgeLog;
use App\Models\KitchenMeal;
use App\Models\KitchenStockItem;
use App\Models\RoleLog;
use App\Models\StaffScheduleWeek;
use App\Models\User;
use App\Services\StaffRoles;
use Database\Factories\ChildFactory;
use Database\Seeders\ChildRecordDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * Role access for the accounts that are not directors (QA, 17 Dec 2026):
 * Chores only, Kitchen only, and Chores + Kitchen — every page and every
 * write, the Switch role button, and role_logs. Test accounts only, made
 * here; password "password".
 */
class RoleAccessTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    /** Director pages, by address. */
    private const DIRECTOR_PAGES = [
        '/dashboard', '/staff', '/staff/export', '/staff/kiosk', '/reports',
        '/settings', '/settings/children', '/settings/rooms', '/settings/company',
        '/settings/administrators', '/settings/login-history',
        '/children', '/attendance', '/calendar', '/floor-plan',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeOutbound();
        config(['daycare.timesheet.clock.enabled' => false]);
    }

    private function staff(string $email, array $attrs = [], ?array $roles = null): User
    {
        $user = User::factory()->create($attrs + ['email' => $email, 'must_change_password' => false, 'role' => 'teacher', 'classroom' => null]);
        if ($roles !== null) {
            $user->forceFill(['allowed_roles' => $roles])->save();
        }

        return $user->fresh();
    }

    private function signIn(User $user)
    {
        return $this->from(route('login'))->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    }

    /** Every write a Chores or Kitchen account must not make, as [method, url, data]. */
    private function directorWrites(User $someone, Chore $chore): array
    {
        return [
            ['put', route('staff.update', $someone), ['name' => 'Renamed', 'email' => $someone->email, 'allowed_roles_sent' => 1, 'allowed_roles' => ['director'], 'director_shown' => 1]],
            ['post', route('chores.store'), ['name' => 'QA new chore']],
            ['delete', route('chores.destroy', $chore), []],
            ['put', route('settings.update'), ['company_name' => 'Renamed']],
            ['put', route('settings.rooms.update'), ['rooms' => []]],
            ['post', route('settings.administrators.remove', $someone), ['confirmed' => 1]],
        ];
    }

    public function test_a_chores_only_account_lands_on_chores_and_opens_nothing_else(): void
    {
        $someone = $this->staff('qa.someone@example.test', ['classroom' => 'Toddler']);
        $chore = Chore::create(['name' => 'QA wipe tables', 'active' => true]);
        $helper = $this->staff('qa.chores@example.test', ['login_type' => 'chores']);

        $this->signIn($helper)->assertRedirect(route('chores.index'));
        $this->assertSame('chores', session(StaffRoles::SESSION_KEY));

        foreach ([...self::DIRECTOR_PAGES, '/kitchen'] as $url) {
            $this->get($url)->assertForbidden();
        }

        // Writes, not just pages: the director's and the kitchen's.
        foreach ($this->directorWrites($someone, $chore) as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertForbidden();
        }
        $this->post(route('kitchen.fridge.store'), ['fridge' => 'Fridge', 'temperature' => 38])->assertForbidden();
        $this->post(route('kitchen.stock.store'), ['name' => 'Milk'])->assertForbidden();
        $this->post(route('kitchen.meals.served', 'lunch'), ['served' => 1])->assertForbidden();
        $this->put(route('kitchen.meals.update', 'lunch'), ['menu' => 'Soup'])->assertForbidden();
        $this->postJson(route('kitchen.fridge.store'), ['fridge' => 'Fridge', 'temperature' => 38])->assertForbidden();

        $this->assertNotSame('Renamed', $someone->fresh()->name);
        $this->assertFalse($someone->fresh()->isAdmin());
        $this->assertSame(1, Chore::count());
        $this->assertSame(0, FridgeLog::count() + KitchenStockItem::count() + KitchenMeal::count());

        // Its own work still goes through.
        $this->post(route('chores.toggle', $chore))->assertRedirect();
        $this->get('/chores')->assertOk();
    }

    public function test_a_kitchen_only_account_reads_allergies_but_never_edits_children(): void
    {
        $someone = $this->staff('qa.someone@example.test', ['classroom' => 'Toddler']);
        $chore = Chore::create(['name' => 'QA wipe tables', 'active' => true]);
        $child = ChildFactory::new()->inRoom('Toddler')->named('Qa', 'Allergykid')->create();
        $child->forceFill(['alerts' => [['type' => 'allergy', 'text' => 'QA peanuts', 'severity' => 'severe']]])->save();
        $cook = $this->staff('qa.cook@example.test', ['login_type' => 'kitchen']);

        $this->signIn($cook)->assertRedirect(route('kitchen.index'));

        $this->get('/kitchen')->assertOk()->assertSee('Allergykid')->assertSee('QA peanuts');

        foreach ([...self::DIRECTOR_PAGES, '/chores', '/check-in'] as $url) {
            $this->get($url)->assertForbidden();
        }
        foreach ($this->directorWrites($someone, $chore) as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertForbidden();
        }
        $this->post(route('chores.toggle', $chore))->assertForbidden();

        // The children's records: read on the Kitchen page, never changed from it.
        $this->put(route('children.update', $child), ['first_name' => 'Changed'])->assertForbidden();
        $this->post(route('children.alerts.store', $child), ['type' => 'allergy', 'text' => 'QA added'])->assertForbidden();
        $this->put(route('children.alerts.update', [$child, 0]), ['type' => 'allergy', 'text' => 'QA edited'])->assertForbidden();
        $this->delete(route('children.alerts.destroy', [$child, 0]))->assertForbidden();
        $this->post(route('children.store'), ['first_name' => 'New', 'last_name' => 'Child'])->assertForbidden();
        $this->assertSame('Qa', $child->fresh()->first_name);
        $this->assertSame([['type' => 'allergy', 'text' => 'QA peanuts', 'severity' => 'severe']], $child->fresh()->alerts);

        // Its own writes go through.
        $this->post(route('kitchen.fridge.store'), ['fridge' => 'Fridge', 'temperature' => 38])->assertRedirect();
        $this->post(route('kitchen.stock.store'), ['name' => 'QA milk', 'quantity' => '1'])->assertRedirect();
        $this->post(route('kitchen.meals.served', 'lunch'), ['served' => 1])->assertRedirect();
        $this->assertSame(1, FridgeLog::count());
        $this->assertSame(1, KitchenStockItem::count());
    }

    public function test_a_chores_and_kitchen_account_sees_exactly_those_two_and_switches(): void
    {
        $both = $this->staff('qa.both@example.test', ['login_type' => 'chores'], ['chores', 'kitchen']);
        $this->assertSame(['chores', 'kitchen'], $both->allowedRoles());

        $this->signIn($both)->assertRedirect(route('choose-role'));
        $html = $this->get(route('choose-role'))->assertOk()->getContent();
        preg_match_all('/data-role-option="([a-z]+)"/', $html, $m);
        $this->assertSame(['chores', 'kitchen'], $m[1]);

        $this->post(route('choose-role.store'), ['role' => 'chores'])->assertRedirect(route('chores.index'));
        $this->get('/chores')->assertOk()->assertSee('data-switch-role', false);
        $this->get('/kitchen')->assertForbidden();
        $first = RoleLog::sole();

        // Switch role: today's role ends, the picker opens, still signed in.
        $this->travel(3)->hours();
        $this->post(route('switch-role'))->assertRedirect(route('choose-role'));
        $this->assertAuthenticatedAs($both);
        $this->assertNull(session(StaffRoles::SESSION_KEY));
        $this->assertNotNull($first->fresh()->ended_at);
        $this->assertSame(0, RoleLog::whereNull('ended_at')->count(), 'no open row until the next pick');
        $this->get('/kitchen')->assertRedirect(route('choose-role'));
        $this->get(route('choose-role'))->assertOk()->assertSee("role: 'chores'", false);

        $this->post(route('choose-role.store'), ['role' => 'kitchen'])->assertRedirect(route('kitchen.index'));
        $this->get('/kitchen')->assertOk();
        $this->get('/chores')->assertForbidden();
        $this->assertSame(['chores', 'kitchen'], RoleLog::orderBy('id')->pluck('role')->all());
        $this->assertSame(1, RoleLog::whereNull('ended_at')->count());

        // Logging out closes the open row and clears the role.
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNull(session(StaffRoles::SESSION_KEY));
        $this->assertSame(0, RoleLog::whereNull('ended_at')->count());
    }

    public function test_switch_role_is_in_the_top_bar_only_with_more_than_one_role(): void
    {
        $cook = $this->staff('qa.cook@example.test', ['login_type' => 'kitchen']);
        $this->signIn($cook);
        $this->get('/kitchen')->assertOk()->assertDontSee('data-switch-role', false)
            // No name, role or Log out in the top bar (17 Dec 2026); the sidebar keeps them.
            ->assertDontSee('data-role-label', false)->assertDontSee('data-top-logout', false);
        // A visit to /switch-role is the picker, never a 404.
        $this->get('/switch-role')->assertRedirect(route('choose-role'));
        $this->post(route('logout'));

        $teacher = $this->staff('qa.teach@example.test', ['classroom' => 'Toddler'], ['kitchen']);
        $this->signIn($teacher)->assertRedirect(route('choose-role'));
        $this->post(route('choose-role.store'), ['role' => 'teacher']);
        $this->get(route('dashboard'))->assertOk()->assertSee('data-switch-role', false)->assertSee(route('switch-role'), false);

        // Switching needs the form's POST: a plain visit ends nothing.
        $this->get('/switch-role')->assertRedirect(route('choose-role'));
        $this->assertSame('teacher', session(StaffRoles::SESSION_KEY));
        $this->assertSame(1, RoleLog::whereNull('ended_at')->count());
    }

    public function test_an_alert_with_no_reaction_says_so_and_nothing_is_filled_in(): void
    {
        $child = ChildFactory::new()->inRoom('Toddler')->named('Qa', 'Noreaction')->create();
        $child->forceFill(['alerts' => [['type' => 'allergy', 'text' => 'QA eczema']]])->save();
        $this->signIn($this->staff('qa.cook@example.test', ['login_type' => 'kitchen']));

        $this->get('/kitchen')->assertOk()
            ->assertSee('QA eczema')
            ->assertSee('No reaction recorded.')
            ->assertDontSee('Hives, upset stomach')
            ->assertDontSee('SEVERE');
    }

    public function test_the_demo_seeder_never_invents_medical_details_on_an_alert(): void
    {
        $child = ChildFactory::new()->inRoom('Toddler')->named('Qa', 'Seeded')->create();
        $alerts = [['type' => 'allergy', 'text' => 'QA seasonal'], ['type' => 'medical', 'text' => 'QA unknown']];
        $child->forceFill(['alerts' => $alerts])->save();

        $this->seed(ChildRecordDemoSeeder::class);

        $this->assertSame($alerts, Child::find($child->id)->alerts);
    }

    public function test_the_chores_menu_has_no_director_links(): void
    {
        $this->signIn($this->staff('qa.chores@example.test', ['login_type' => 'chores']));
        $html = $this->get('/chores')->assertOk()->getContent();

        preg_match_all('#<span x-show="!collapsed">([^<]+)</span>#', $html, $m);
        $this->assertSame(['Chores', 'Teacher Attendance', 'Schedule', 'Messages', 'My Schedule', 'My Leave'], $m[1]);
        foreach (['dashboard', 'staff.index', 'staff.kiosk', 'reports.index', 'settings.index', 'children.index', 'attendance.index', 'floor-plan.index', 'kitchen.index', 'dss.index', 'calendar.index'] as $name) {
            $this->assertStringNotContainsString('href="'.route($name).'"', $html, $name.' must not be in the Chores menu');
        }
    }

    public function test_a_role_taken_away_mid_session_is_blocked_on_the_next_request(): void
    {
        $both = $this->staff('qa.both@example.test', ['login_type' => 'chores'], ['chores', 'kitchen']);
        $this->signIn($both);
        $this->post(route('choose-role.store'), ['role' => 'kitchen']);
        $this->get('/kitchen')->assertOk();

        // The director takes Kitchen away while they are working as it.
        $both->forceFill(['allowed_roles' => ['chores']])->save();
        $this->actingAs($both->fresh());

        $this->get('/kitchen')->assertForbidden();
        $this->post(route('kitchen.fridge.store'), ['fridge' => 'Fridge', 'temperature' => 38])->assertForbidden();
        $this->assertSame('chores', session(StaffRoles::SESSION_KEY), 'the one role left');
        $this->assertSame(0, FridgeLog::count());
    }

    public function test_only_an_admin_rebuilds_the_staff_schedule(): void
    {
        $teacher = $this->staff('qa.teach@example.test', ['classroom' => 'Toddler']);
        $helper = $this->staff('qa.chores@example.test', ['login_type' => 'chores']);

        foreach ([$teacher, $helper] as $who) {
            $this->signIn($who);
            $this->post(route('staff-schedule.generate'), ['week' => today()->toDateString()])->assertForbidden();
            $this->post(route('logout'));
        }
        $this->assertSame(0, StaffScheduleWeek::count());
    }
}
