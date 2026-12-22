<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\Chore;
use App\Models\ChoreCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Login types (Jordan, 11 Dec 2026): the director picks, on the Teachers form
 * or the Staff page, whether a staff account signs in as Teacher, Kitchen,
 * Chores or Director — and a Kitchen or Chores login reaches its own page and
 * nothing else that needs a sign-in.
 */
class LoginTypesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // An admin with no job title is the owner (User::isOwner).
        $this->owner = User::factory()->create(['role' => 'admin', 'job_role' => null]);
    }

    private function staff(?string $loginType, array $extra = []): User
    {
        $user = User::factory()->create(array_merge(['role' => 'teacher'], $extra));
        $user->forceFill(['login_type' => $loginType])->save();

        return $user;
    }

    private function child(string $lan, string $first, string $room, string $allergy): Child
    {
        return Child::create([
            'lan' => $lan, 'first_name' => $first, 'last_name' => 'Kid', 'status' => 'Active',
            'classroom' => $room, 'classroom_override' => $room,
            'alerts' => [['type' => 'allergy', 'text' => $allergy, 'severity' => 'severe']],
        ]);
    }

    private function formFor(User $teacher, array $overrides = []): array
    {
        return array_merge(['name' => $teacher->name, 'email' => $teacher->email], $overrides);
    }

    // ---- choosing it -------------------------------------------------

    public function test_the_teacher_form_offers_every_login_type_to_the_director(): void
    {
        $this->actingAs($this->owner)->get(route('teachers.create'))
            ->assertOk()
            // The Role decides access since 23 Dec 2026; the boxes are gone.
            ->assertDontSee('Works as')
            ->assertSee('name="access_from_role" value="1"', false)
            ->assertSee('<option value="Kitchen"', false)
            ->assertSee('>Director</option>', false)
            ->assertSee('>Administrator</option>', false)
            ->assertDontSee('(director only)');
    }

    public function test_a_new_account_can_be_made_a_kitchen_login(): void
    {
        $this->actingAs($this->owner)->post(route('teachers.store'), [
            'name' => 'Cook Carla',
            'email' => 'carla@example.test',
            'send_invite' => '0',
            'password' => 'Kitchen-pass-2026',
            'password_confirmation' => 'Kitchen-pass-2026',
            'login_type' => 'kitchen',
        ])->assertRedirect();

        $carla = User::where('email', 'carla@example.test')->firstOrFail();
        $this->assertSame('teacher', $carla->role);
        $this->assertSame('kitchen', $carla->login_type);
        $this->assertTrue($carla->isLimitedLogin());
    }

    public function test_editing_a_teacher_switches_them_to_chores_and_back(): void
    {
        $teacher = $this->staff(null);

        $this->actingAs($this->owner)->put(route('teachers.update', $teacher), $this->formFor($teacher, ['login_type' => 'chores']))->assertRedirect();
        $this->assertSame('chores', $teacher->fresh()->login_type);

        $this->actingAs($this->owner)->put(route('teachers.update', $teacher), $this->formFor($teacher, ['login_type' => 'teacher']))->assertRedirect();
        $this->assertNull($teacher->fresh()->login_type);
        $this->assertFalse($teacher->fresh()->isLimitedLogin());
    }

    public function test_the_staff_details_tab_sets_the_login_type_too(): void
    {
        $teacher = $this->staff(null);

        $this->actingAs($this->owner)->put(route('staff.update', $teacher), $this->formFor($teacher, ['login_type' => 'kitchen']))->assertRedirect();

        $this->assertSame('kitchen', $teacher->fresh()->login_type);
    }

    public function test_the_director_can_make_a_teacher_a_director(): void
    {
        $teacher = $this->staff('chores', ['job_role' => 'Assistant']);

        $this->actingAs($this->owner)->put(route('teachers.update', $teacher), $this->formFor($teacher, ['login_type' => 'director', 'job_role' => 'Assistant']))->assertRedirect();

        $fresh = $teacher->fresh();
        $this->assertSame('admin', $fresh->role);
        // The login, not the job (QA B-34): the job stays Assistant.
        $this->assertSame('director', $fresh->login_type);
        $this->assertSame('Assistant', $fresh->job_role);
        $this->assertTrue($fresh->isDirector());
        $this->assertTrue($fresh->isOwner());
    }

    public function test_an_office_admin_cannot_hand_out_a_director_login(): void
    {
        $office = User::factory()->create(['role' => 'admin', 'job_role' => 'Administrator']);
        $teacher = $this->staff(null);

        // Not offered on the form…
        $this->actingAs($office)->get(route('teachers.edit', $teacher))
            ->assertOk()->assertDontSee('<option value="director"', false);

        // …and refused if sent anyway, on both forms, with nothing saved.
        $this->actingAs($office)->put(route('teachers.update', $teacher), $this->formFor($teacher, ['login_type' => 'director']))
            ->assertSessionHasErrors('login_type');
        $this->actingAs($office)->put(route('staff.update', $teacher), $this->formFor($teacher, ['login_type' => 'director']))
            ->assertSessionHasErrors('login_type');

        $this->assertSame('teacher', $teacher->fresh()->role);
        $this->assertNotSame('Director', $teacher->fresh()->job_role);
    }

    public function test_an_unknown_login_type_is_refused(): void
    {
        $teacher = $this->staff(null);

        $this->actingAs($this->owner)->put(route('teachers.update', $teacher), $this->formFor($teacher, ['login_type' => 'admin']))
            ->assertSessionHasErrors('login_type');

        $this->assertSame('teacher', $teacher->fresh()->role);
    }

    public function test_a_teacher_cannot_change_their_own_login_type(): void
    {
        $teacher = $this->staff('chores');

        $this->actingAs($teacher)->put(route('teachers.update', $teacher), $this->formFor($teacher, ['login_type' => 'teacher']))
            ->assertForbidden();

        $this->assertSame('chores', $teacher->fresh()->login_type);
    }

    // ---- what a Kitchen login reaches --------------------------------

    public function test_a_kitchen_login_lands_on_the_kitchen_list(): void
    {
        $cook = $this->staff('kitchen');

        // Signing in lands there (below); the dashboard is the Director's and
        // Teacher's, refused to the Kitchen role (role selection, Dec 2026).
        $this->actingAs($cook)->get(route('dashboard'))->assertForbidden();
        $this->actingAs($cook)->get(route('kitchen.index'))->assertOk();
    }

    public function test_signing_in_as_kitchen_ends_on_a_page_it_may_open(): void
    {
        config(['daycare.timesheet.clock.enabled' => false]);
        $cook = $this->staff('kitchen', ['password' => 'Kitchen-pass-2026']);

        // Straight to the Kitchen page: one role, no picker (Dec 2026).
        $this->post(route('login'), ['email' => $cook->email, 'password' => 'Kitchen-pass-2026'])
            ->assertRedirect(route('kitchen.index'));

        $this->get(route('dashboard'))->assertForbidden();
        $this->get(route('kitchen.index'))->assertOk();
    }

    public function test_a_kitchen_login_sees_alerts_for_every_room(): void
    {
        $cook = $this->staff('kitchen', ['classroom' => null, 'classrooms' => []]);
        $this->child('10301', 'Peanut', 'Toddlers', 'Peanuts');
        $this->child('10302', 'Dairy', 'PreK', 'Milk');

        $page = $this->actingAs($cook)->get(route('kitchen.index'))->assertOk();

        $page->assertSee('Toddlers')->assertSee('PreK');
    }

    public function test_a_kitchen_login_cannot_open_the_rest_of_the_app(): void
    {
        $cook = $this->staff('kitchen');
        $child = $this->child('10303', 'Ella', 'Toddlers', 'Peanuts');

        foreach ([
            route('children.index'), route('children.show', $child), route('attendance.index'),
            route('check-in.index'), route('staff-schedule.index'),
            route('calendar.index'), route('floor-plan.index'), route('chores.index'), route('comments.index'),
        ] as $url) {
            $this->actingAs($cook)->get($url)->assertForbidden();
        }

        $this->actingAs($cook)->post(route('staff-schedule.generate'))->assertForbidden();
    }

    public function test_a_kitchen_login_keeps_its_own_account_pages(): void
    {
        config(['daycare.timesheet.clock.enabled' => true]);
        $cook = $this->staff('kitchen');

        foreach ([route('profile.edit'), route('staff-schedule.mine'), route('leave.index'), route('clock.index')] as $url) {
            $this->actingAs($cook)->get($url)->assertOk();
        }
    }

    public function test_the_kitchen_menu_shows_only_its_links(): void
    {
        $cook = $this->staff('kitchen');

        $this->actingAs($cook)->get(route('kitchen.index'))
            ->assertSee('Kitchen')
            ->assertSee('My Schedule')
            ->assertDontSee('href="'.route('children.index').'"', false)
            ->assertDontSee('href="'.route('check-in.index').'"', false)
            // Messages is the Kitchen role's too (role selection, Dec 2026).
            ->assertSee('href="'.route('messages.index').'"', false);
    }

    // ---- what a Chores login reaches ---------------------------------

    public function test_a_chores_login_lands_on_chores_and_ticks_one_off(): void
    {
        $helper = $this->staff('chores');
        $chore = Chore::create(['name' => 'Mop the kitchen floor', 'area' => 'Kitchen']);

        $this->actingAs($helper)->get(route('dashboard'))->assertForbidden();
        $this->actingAs($helper)->get(route('chores.index'))->assertOk()->assertSee('Mop the kitchen floor');

        $this->actingAs($helper)->post(route('chores.toggle', $chore))->assertRedirect();

        $check = ChoreCheck::firstOrFail();
        $this->assertSame($helper->id, $check->user_id);
        $this->assertSame(today()->toDateString(), $check->done_on->toDateString());

        $this->actingAs($helper)->get(route('chores.index'))->assertSee('Done by '.$helper->name);

        // A second tap takes the tick back.
        $this->actingAs($helper)->post(route('chores.toggle', $chore));
        $this->assertSame(0, ChoreCheck::count());
    }

    public function test_a_chores_login_cannot_open_the_kitchen_list_or_children(): void
    {
        $helper = $this->staff('chores');

        $this->actingAs($helper)->get(route('kitchen.index'))->assertForbidden();
        $this->actingAs($helper)->get(route('children.index'))->assertForbidden();
        // Teacher Attendance is the Chores role's (role selection, Dec 2026).
        $this->actingAs($helper)->get(route('check-in.index'))->assertOk();
    }

    public function test_only_the_office_writes_the_chores_list(): void
    {
        $helper = $this->staff('chores');
        $teacher = $this->staff(null);

        $this->actingAs($helper)->post(route('chores.store'), ['name' => 'Nap'])->assertForbidden();
        $this->actingAs($teacher)->post(route('chores.store'), ['name' => 'Nap'])->assertForbidden();
        $this->assertSame(0, Chore::count());

        $this->actingAs($this->owner)->post(route('chores.store'), ['name' => 'Sanitize toys', 'area' => 'Toddlers'])->assertRedirect(route('chores.index'));
        $chore = Chore::firstOrFail();

        $this->actingAs($helper)->delete(route('chores.destroy', $chore))->assertForbidden();
        $this->actingAs($this->owner)->delete(route('chores.destroy', $chore))->assertRedirect();

        // Off the list, not deleted.
        $this->assertFalse($chore->fresh()->active);
        $this->actingAs($helper)->get(route('chores.index'))->assertDontSee('Sanitize toys');
    }

    public function test_the_director_sees_who_did_what_and_can_look_back(): void
    {
        $helper = $this->staff('chores', ['name' => 'Helper Hana']);
        $chore = Chore::create(['name' => 'Wipe tables']);
        ChoreCheck::create(['chore_id' => $chore->id, 'done_on' => today()->subDay()->toDateString(), 'user_id' => $helper->id, 'done_at' => now()->subDay()]);

        $this->actingAs($this->owner)->get(route('chores.index'))
            ->assertOk()->assertSee('Add a chore')->assertSee('0 of 1 done');

        $this->actingAs($this->owner)->get(route('chores.index', ['date' => today()->subDay()->toDateString()]))
            ->assertOk()->assertSee('Done by Helper Hana')->assertSee('read-only')
            ->assertDontSee(route('chores.toggle', $chore));

        // A Chores login's ?date= is ignored: they work today.
        $this->actingAs($helper)->get(route('chores.index', ['date' => today()->subDay()->toDateString()]))
            ->assertOk()->assertDontSee('Done by Helper Hana');
    }

    public function test_a_removed_chore_cannot_be_ticked(): void
    {
        $helper = $this->staff('chores');
        $chore = Chore::create(['name' => 'Old job', 'active' => false]);

        $this->actingAs($helper)->post(route('chores.toggle', $chore))->assertNotFound();
    }

    // ---- how they read elsewhere -------------------------------------

    public function test_an_untitled_chores_login_reads_as_chores_not_teacher(): void
    {
        $helper = $this->staff('chores', ['name' => 'Helper Hana', 'job_role' => null]);
        $cook = $this->staff('kitchen', ['job_role' => 'Cook']);
        $teacher = $this->staff(null, ['job_role' => null]);

        $this->assertSame('Chores', $helper->jobRole());
        // A stored Cook reads as Kitchen since 23 Dec 2026.
        $this->assertSame('Kitchen', $cook->jobRole(), 'a job title, where there is one, still wins');

        // The filter the staff screens offer matches what they read as.
        $this->assertTrue(User::jobRoleIs('Chores')->whereKey($helper->id)->exists());
        $this->assertFalse(User::jobRoleIs('Teacher')->whereKey($helper->id)->exists());
        $this->assertTrue(User::jobRoleIs('Teacher')->whereKey($teacher->id)->exists());

        $this->actingAs($this->owner)->get(route('staff.index'))->assertSee('Helper Hana · Chores');
    }

    public function test_the_403_page_names_the_login_and_leads_back_to_its_page(): void
    {
        $cook = $this->staff('kitchen');

        $this->actingAs($cook)->get(route('children.index'))
            ->assertForbidden()
            ->assertSee('Your Kitchen role cannot open this page.')
            ->assertSee('Back to the Kitchen')
            ->assertSee('href="'.route('kitchen.index').'"', false);

        $this->actingAs($this->staff('chores'))->get(route('children.index'))
            ->assertSee('Back to Chores');
    }

    public function test_an_ordinary_403_still_reads_sensibly(): void
    {
        $teacher = $this->staff(null);

        $this->actingAs($teacher)->get(route('chores.index'))->assertOk();
        $this->actingAs($teacher)->get(route('teachers.index'))
            ->assertForbidden()
            ->assertSee('Your account does not have access to this page.')
            ->assertSee('Go to my dashboard');
    }

    // ---- nothing else changes ----------------------------------------

    public function test_an_ordinary_teacher_is_untouched(): void
    {
        $teacher = $this->staff(null);

        $this->assertFalse($teacher->isLimitedLogin());
        $this->assertSame('teacher', $teacher->loginType());
        $this->actingAs($teacher)->get(route('dashboard'))->assertOk();
        $this->actingAs($teacher)->get(route('children.index'))->assertOk();
    }

    public function test_kitchen_and_chores_logins_are_off_the_room_schedule(): void
    {
        $this->assertTrue($this->staff('kitchen')->isOffSchedule());
        $this->assertTrue($this->staff('chores')->isOffSchedule());
    }

    public function test_the_public_kiosks_still_open_for_a_signed_in_kitchen_login(): void
    {
        $cook = $this->staff('kitchen');

        $this->actingAs($cook)->get(route('login'))->assertRedirect();
        $this->actingAs($cook)->get(route('kiosk.index'))->assertStatus(200);
    }

    public function test_the_redesigned_chores_page_has_filters_areas_and_a_count_in_the_menu(): void
    {
        $helper = $this->staff('chores', ['name' => 'Helper Hana']);
        $mop = Chore::create(['name' => 'Mop the kitchen floor', 'area' => 'Kitchen', 'position' => 1]);
        $toys = Chore::create(['name' => 'Sanitize toys', 'area' => 'Toddlers', 'position' => 2]);
        Chore::create(['name' => 'Wipe lunch tables', 'area' => 'Lunch room', 'position' => 3]);
        ChoreCheck::create(['chore_id' => $toys->id, 'done_on' => today()->toDateString(), 'user_id' => $helper->id, 'done_at' => now()]);

        $html = $this->actingAs($this->owner)->get(route('chores.index'))->assertOk()
            ->assertSee('Daily jobs')->assertSee('1 of 3 done')->assertSee('2 still to do')
            ->assertSee('Done by Helper Hana')
            ->getContent();
        // The office menu has no Chores link since 22 Dec 2026 (parked); the
        // count is on the Chores workspace's menu, below.
        $this->assertStringNotContainsString('data-chores-left', $this->actingAs($this->owner)->get(route('dashboard'))->getContent());
        foreach (['all', 'todo', 'done'] as $filter) {
            $this->assertStringContainsString('data-chores-filter="'.$filter.'"', $html);
        }
        foreach (Chore::AREAS as $area) {
            $this->assertStringContainsString('data-chore-area="'.$area.'"', $html, $area.' is a Where choice');
        }
        $this->assertStringContainsString('data-area="Toddlers"', $html);
        $this->assertStringContainsString('data-done="1"', $html);
        $this->assertStringNotContainsString('return confirm(', $html);

        // Adding with a Where chip keeps the area.
        $this->actingAs($this->owner)->post(route('chores.store'), ['name' => 'Wipe high chairs', 'area' => 'Infants'])->assertRedirect();
        $this->assertDatabaseHas('chores', ['name' => 'Wipe high chairs', 'area' => 'Infants', 'active' => true]);

        // The Chores login: the list and By area, no Add card, no bin, no day arrows.
        $mine = $this->actingAs($helper)->get(route('chores.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-chores-by-area', $mine);
        $this->assertStringContainsString('data-chores-left', $mine);
        $this->assertStringNotContainsString('data-chore-add', $mine);
        $this->assertStringNotContainsString('data-chore-remove', $mine);
        $this->assertStringNotContainsString('aria-label="The day before"', $mine);
        $this->assertStringContainsString(route('chores.toggle', $mop), $mine);
    }

    public function test_the_director_edits_a_chores_job_and_where(): void
    {
        $helper = $this->staff('chores', ['name' => 'Helper Hana']);
        $teacher = User::factory()->create(['role' => 'teacher', 'must_change_password' => false]);
        $chore = Chore::create(['name' => 'Mop floor', 'area' => 'Kitchen', 'position' => 1]);
        ChoreCheck::create(['chore_id' => $chore->id, 'done_on' => today()->toDateString(), 'user_id' => $helper->id, 'done_at' => now()]);

        // The pencil and its form are the director's.
        $html = $this->actingAs($this->owner)->get(route('chores.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-chore-edit', $html);
        $this->assertStringContainsString('action="'.route('chores.update', $chore).'"', $html);
        $this->assertStringNotContainsString('data-chore-edit', $this->actingAs($helper)->get(route('chores.index'))->getContent());

        // Rename and move it.
        $this->actingAs($this->owner)->put(route('chores.update', $chore), ['name' => '  Mop the kitchen floor ', 'area' => 'Lunch room', 'editing_chore' => $chore->id])
            ->assertRedirect(route('chores.index'))->assertSessionHas('success', '“Mop floor” is now “Mop the kitchen floor”.');
        $this->assertSame(['Mop the kitchen floor', 'Lunch room'], [$chore->fresh()->name, $chore->fresh()->area]);
        $this->assertSame(1, ChoreCheck::where('chore_id', $chore->id)->count(), 'today\'s tick stays');

        // No area is allowed; a blank name is not.
        $this->actingAs($this->owner)->put(route('chores.update', $chore), ['name' => 'Mop the kitchen floor', 'area' => ''])->assertRedirect();
        $this->assertNull($chore->fresh()->area);
        $this->actingAs($this->owner)->from(route('chores.index'))->put(route('chores.update', $chore), ['name' => '', 'area' => 'Kitchen', 'editing_chore' => $chore->id])
            ->assertSessionHasErrorsIn('chore'.$chore->id, 'name');
        $this->assertSame('Mop the kitchen floor', $chore->fresh()->name);

        // Nobody else edits: a Chores login or a teacher.
        foreach ([$helper, $teacher] as $who) {
            $this->actingAs($who)->put(route('chores.update', $chore), ['name' => 'Hacked', 'area' => 'Outside'])->assertForbidden();
        }
        $this->assertSame('Mop the kitchen floor', $chore->fresh()->name);

        // A chore taken off the list cannot be edited.
        $chore->update(['active' => false]);
        $this->actingAs($this->owner)->put(route('chores.update', $chore), ['name' => 'Back', 'area' => 'Kitchen'])->assertNotFound();
    }
}
