<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Models\User;
use App\Services\ParentAppRoster;
use App\Services\ParentPortal;
use App\Services\Texter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Invite codes (25 Nov 2026, "Option C"): the office makes a code and a link
 * for a child's app grown-up and hands it over itself. A missing or short
 * cell number no longer stops a family joining; a child still needing a
 * choice is picked first. Next to the texted invite, which still works.
 */
class InvitationCodeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<string, Child> */
    private array $c = [];

    /** @var array<string, Person> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-24 10:00', config('app.timezone')));
        $this->app->instance(Texter::class, new class extends Texter
        {
            public function send(string $from, string $to, string $body, array $mediaUrls = []): bool { return true; }

            public function sendSecret(string $from, string $to, string $body, string $logBody): bool { return true; }
        });
        config(['app.url' => 'https://jordan.example.test', 'daycare.parent_app.public_url' => null]);

        $this->admin = User::create(['name' => 'Dana Reyes', 'email' => 'dana@example.com', 'password' => 'password', 'role' => 'admin']);

        // No cell at all, and a number without its area code.
        $this->c['kai'] = $this->child('Kai', 'Short');
        $this->p['rosa'] = $this->link('kai', 'Rosa Short', '', 'Mother');
        $this->c['ben'] = $this->child('Ben', 'Okafor');
        $this->p['ada'] = $this->link('ben', 'Ada Okafor', '555-0199', 'Mother');

        // A good number: the texted invite.
        $this->c['theo'] = $this->child('Theo', 'Martin');
        $this->p['paul'] = $this->link('theo', 'Paul Martin', '(555) 555-0178', 'Father');

        // Two who could: a choice first.
        $this->c['adyan'] = $this->child('Adyan', 'Chowdhury');
        $this->p['tamanna'] = $this->link('adyan', 'Tamanna Khan', '(555) 555-7035', 'Mother');
        $this->p['amir'] = $this->link('adyan', 'Amir Chowdhury', '(555) 555-9884', 'Father');

        // The office's test account.
        $this->c['aariz'] = $this->child('Aariz', 'Alam');
        $this->p['test'] = $this->link('aariz', 'Test Parent', '', 'Test');
    }

    public function test_a_code_is_made_for_a_grown_up_with_no_cell_number(): void
    {
        $res = $this->makeCode('kai', 'rosa')
            ->assertOk()
            ->assertJsonPath('row.task', 'code')
            ->assertJsonPath('invite.status', 'active')
            ->assertJsonPath('invite.title', 'Rosa Short for Kai')
            ->assertJsonPath('invite.expires', 'Tue, Dec 8');

        $code = $res->json('invite.code');
        $this->assertMatchesRegularExpression('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}$/', $code);
        $this->assertStringStartsWith('https://jordan.example.test/join/', $res->json('invite.link'));
        $this->assertSame('Hi Rosa, join Kai’s AngelNest app: '.$res->json('invite.link').' or enter code '.$code.' at jordan.example.test/join. Expires Tue, Dec 8.', $res->json('invite.message'));
        $this->assertStringStartsWith('data:image/svg+xml', $res->json('invite.qr'));
        $this->assertStringContainsString('Code ready · expires Dec 8', $res->json('html'));
        $this->assertStringContainsString('No text needed — share the code', $res->json('html'));

        // Stored as a code, to no number; the code itself only encrypted.
        $invite = ParentInvite::sole();
        $this->assertSame(['code', null], [$invite->kind, $invite->phone]);
        $this->assertStringNotContainsString(str_replace('-', '', $code), (string) DB::table('parent_invites')->value('code_secret'));
        $this->assertSame(Person::APP_INVITED, $this->p['rosa']->fresh()->app_status);
        // Rosa is now marked the app grown-up, Texts ticked.
        $this->assertTrue((bool) ChildPerson::where('person_id', $this->p['rosa']->id)->value('is_app_parent'));
        $this->assertTrue(DB::table('activity_log')->where('event', 'invite_code_made')->exists());

        // "Need a fix" no longer counts Kai: a code needs no number.
        // Ben (short number), Adyan (a choice) and Aariz (no cell) still do.
        $this->assertSame(3, $res->json('needsFix'));

        // Show code gives the same code back.
        $this->actingAs($this->admin)->getJson(route('parent-app.invitations.show', $invite))->assertOk()->assertJsonPath('invite.code', $code);
    }

    public function test_a_parent_joins_with_the_code(): void
    {
        $res = $this->makeCode('kai', 'rosa');
        $code = $res->json('invite.code');
        $token = basename($res->json('invite.link'));

        // The link fills the code in; nothing about Kai shows before it's used.
        $this->get(route('join.token', $token))->assertOk()
            ->assertSee('Join your child’s family app', false)
            ->assertSee('value="'.$code.'"', false)
            ->assertSee('autocomplete="one-time-code"', false)
            ->assertDontSee('Kai')->assertDontSee('Short')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->post(route('join.check'), ['code' => strtolower(str_replace('-', ' ', $code))])->assertRedirect(route('join.account'));

        // Then the child's first name and room — never the last name.
        $this->get(route('join.account'))->assertOk()
            ->assertSee('Hi Rosa!')->assertSee('Kai')->assertSee('Toddler')
            ->assertDontSee('Short');

        $this->post(route('join.complete'), ['username' => 'Rosa.S', 'password' => 'Sunflower7', 'password_confirmation' => 'Sunflower7'])
            ->assertRedirect(route('join.done'));
        $this->followRedirects($this->get(route('join.done')))->assertSee('rosa.s');

        $rosa = $this->p['rosa']->fresh();
        $this->assertSame(Person::APP_ACTIVE, $rosa->app_status);
        $this->assertNotNull(ParentInvite::sole()->used_at);
        $this->assertSame($rosa->id, app(ParentPortal::class)->passwordLogin('rosa.s', 'Sunflower7')?->id);
        $this->assertSame('on', ParentAppRoster::rowFor(app(ParentAppRoster::class)->rows(), $this->c['kai']->id)['task']);
        $this->assertTrue(DB::table('activity_log')->where('event', 'invite_code_used')->exists());

        // Used: it can't be used again.
        $this->post(route('join.check'), ['code' => $code])->assertRedirect(route('join.form'))->assertSessionHas('join_error', 'used');
        $this->followRedirects($this->post(route('join.check'), ['code' => $code]))->assertSee('This code has already been used');
    }

    public function test_an_expired_code_is_refused(): void
    {
        $code = $this->makeCode('kai', 'rosa')->json('invite.code');
        $this->travel(15)->days();

        $this->followRedirects($this->post(route('join.check'), ['code' => $code]))
            ->assertSee('This code has expired')->assertSee('role="alert"', false)->assertSee('aria-invalid="true"', false);
        $this->assertSame('expired', app(ParentAppRoster::class)->rows()->firstWhere('child.id', $this->c['kai']->id)['task']);
        $this->actingAs($this->admin)->get(route('parent-app.index'))->assertSee('Code expired · regenerate')->assertSee('Regenerate code')->assertSee('1 code expired');
    }

    public function test_a_revoked_code_stops_working(): void
    {
        $res = $this->makeCode('kai', 'rosa');
        $invite = ParentInvite::sole();

        $this->actingAs($this->admin)->deleteJson(route('parent-app.invitations.destroy', $invite))->assertOk()
            ->assertJsonPath('message', 'Code stopped — it no longer works.')
            ->assertJsonPath('row.task', 'nocell');
        $this->assertTrue(DB::table('activity_log')->where('event', 'invite_code_stopped')->exists());

        auth()->logout();
        $this->followRedirects($this->post(route('join.check'), ['code' => $res->json('invite.code')]))->assertSee('This code no longer works');
    }

    public function test_a_new_code_stops_the_old_one(): void
    {
        $old = $this->makeCode('kai', 'rosa')->json('invite.code');
        $new = $this->actingAs($this->admin)->postJson(route('parent-app.invitations.regenerate', ParentInvite::sole()))
            ->assertOk()->assertJsonPath('message', 'New code made — the old one no longer works.')->json('invite.code');
        $this->assertNotSame($old, $new);
        $this->assertSame(1, ParentInvite::codes()->active()->count());

        auth()->logout();
        $this->post(route('join.check'), ['code' => $old])->assertSessionHas('join_error', 'cancelled');
        $this->post(route('join.check'), ['code' => $new])->assertRedirect(route('join.account'));
    }

    public function test_wrong_codes_are_refused_and_held_to_five_a_minute(): void
    {
        $this->followRedirects($this->post(route('join.check'), ['code' => 'ZZZZ-ZZZZ']))->assertSee('We couldn’t find that code', false);
        foreach (range(2, 5) as $i) {
            $this->post(route('join.check'), ['code' => 'ZZZZ-ZZZ'.$i])->assertSessionHas('join_error', 'not_found');
        }
        $this->post(route('join.check'), ['code' => 'ZZZZ-ZZZZ'])->assertSessionHas('join_error', 'throttled');
        $this->followRedirects($this->get(route('join.form')))->assertOk();
    }

    public function test_ten_wrong_codes_against_a_link_lock_it(): void
    {
        $res = $this->makeCode('kai', 'rosa');
        $token = basename($res->json('invite.link'));
        ParentInvite::sole()->forceFill(['attempts' => 9])->save();

        $this->from(route('join.token', $token))->post(route('join.check'), ['code' => 'ZZZZ-ZZZZ', 'token' => $token])
            ->assertRedirect(route('join.token', $token))->assertSessionHas('join_error', 'locked');
        $this->assertSame(10, ParentInvite::sole()->attempts);

        // Even the right code no longer works; the office makes a new one.
        $this->post(route('join.check'), ['code' => $res->json('invite.code')])->assertSessionHas('join_error', 'locked');
        $this->followRedirects($this->get(route('join.token', $token)))->assertSee('This code is locked');
        $this->assertSame('expired', app(ParentAppRoster::class)->rows()->firstWhere('child.id', $this->c['kai']->id)['task']);
    }

    public function test_only_the_office_makes_codes(): void
    {
        $teacher = User::create(['name' => 'Tia Teacher', 'email' => 'tia@example.com', 'password' => 'password', 'role' => 'teacher', 'classroom' => 'Toddler']);
        $this->makeCode('kai', 'rosa');
        $invite = ParentInvite::sole();

        $this->actingAs($teacher)->postJson(route('parent-app.invitations.store'), ['child_id' => $this->c['ben']->id, 'person_id' => $this->p['ada']->id])->assertForbidden();
        $this->actingAs($teacher)->postJson(route('parent-app.invitations.bulk'), ['child_ids' => [$this->c['ben']->id]])->assertForbidden();
        $this->actingAs($teacher)->getJson(route('parent-app.invitations.show', $invite))->assertForbidden();
        $this->actingAs($teacher)->deleteJson(route('parent-app.invitations.destroy', $invite))->assertForbidden();
        $this->actingAs($teacher)->get(route('parent-app.invitations.print', $invite))->assertForbidden();
        $this->assertSame(1, ParentInvite::count());
        $this->assertNull($invite->fresh()->cancelled_at);

        auth()->logout();
        $this->get(route('parent-app.invitations.print', $invite))->assertRedirect(route('login'));
    }

    public function test_a_child_needing_a_choice_is_picked_first(): void
    {
        $this->actingAs($this->admin)->postJson(route('parent-app.invitations.store'), ['child_id' => $this->c['adyan']->id, 'person_id' => $this->p['amir']->id])
            ->assertStatus(422)->assertJsonPath('message', 'Pick Adyan’s app grown-up first, then make a code.');

        $this->actingAs($this->admin)->postJson(route('children.people.app-parent', [$this->c['adyan'], $this->p['amir']]), ['back' => 1])->assertOk();
        $this->makeCode('adyan', 'amir')->assertOk()->assertJsonPath('row.task', 'code');
    }

    public function test_one_code_covers_every_record_and_a_sibling_already_picked(): void
    {
        // Jace twice; Jessica (no cell) on both. Her other child Lea already has her as the app grown-up.
        $jessica = Person::create(['name' => 'Jessica Miller', 'cell' => null]);
        foreach ([1, 2] as $i) {
            $this->c['jace'.$i] = $this->child('Jace', 'Miller', ['classroom' => 'Infant', 'classroom_override' => 'Infant', 'dob' => '2026-01-07']);
            ChildPerson::create(['child_id' => $this->c['jace'.$i]->id, 'person_id' => $jessica->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true]);
        }
        $this->c['lea'] = $this->child('Lea', 'Miller', ['dob' => '2023-05-02']);
        ChildPerson::create(['child_id' => $this->c['lea']->id, 'person_id' => $jessica->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true, 'is_app_parent' => true]);

        $res = $this->actingAs($this->admin)->postJson(route('parent-app.invitations.store'), ['child_id' => $this->c['jace2']->id, 'person_id' => $jessica->id])
            ->assertOk()->assertJsonPath('lan', $this->c['jace1']->lan)
            ->assertJsonPath('invite.sub', 'Infant · Covers both of Jace’s records');

        auth()->logout();
        $this->post(route('join.check'), ['code' => $res->json('invite.code')]);
        $this->post(route('join.complete'), ['username' => 'jess', 'password' => 'Sunflower7', 'password_confirmation' => 'Sunflower7'])->assertRedirect(route('join.done'));

        $this->assertSame(3, ChildPerson::where('person_id', $jessica->id)->where('is_app_parent', true)->count());
        $this->assertEqualsCanonicalizing(
            [$this->c['jace1']->id, $this->c['jace2']->id, $this->c['lea']->id],
            app(ParentPortal::class)->children($jessica->fresh())->pluck('id')->all(),
        );
    }

    public function test_the_text_invite_still_works_beside_a_code(): void
    {
        $this->actingAs($this->admin)->postJson(route('parent-app.invite', $this->c['theo']))->assertOk()->assertJsonPath('row.task', 'nudge');
        $this->assertSame(1, ParentInvite::texts()->count());

        // "Use a code instead": the code is out, the texted link still works.
        $this->makeCode('theo', 'paul')->assertOk()->assertJsonPath('row.task', 'code');
        $this->assertNull(ParentInvite::texts()->sole()->cancelled_at);

        // A resend by text doesn't stop the code.
        $this->actingAs($this->admin)->postJson(route('parent-app.invite', $this->c['theo']))->assertOk();
        $this->assertSame(1, ParentInvite::codes()->active()->count());

        // The /invite page knows only texted links.
        $this->get('/invite/'.basename(ParentInvite::codes()->sole()->token_secret))->assertNotFound();
    }

    public function test_codes_in_bulk_skip_a_choice_and_the_test_parent(): void
    {
        $ids = collect($this->c)->map->id->values()->all();

        $this->actingAs($this->admin)->postJson(route('parent-app.invitations.bulk'), ['child_ids' => $ids])
            ->assertOk()
            ->assertJsonPath('made', 3) // Kai, Ben, Theo
            ->assertJsonPath('skipped', 2) // Adyan (a choice), Aariz (the Test Parent)
            ->assertJsonPath('message', '3 invite codes made · 2 skipped.');

        $this->assertSame(0, ParentInvite::where('person_id', $this->p['test']->id)->count());
        $this->assertFalse((bool) ChildPerson::where('person_id', $this->p['test']->id)->value('is_app_parent'));
        $this->assertSame(0, ParentInvite::whereIn('person_id', [$this->p['tamanna']->id, $this->p['amir']->id])->count());

        // A second go makes none: each has a live code.
        $this->travel(31)->seconds(); // a deliberate repeat, not a double click (see SendOnce)
        $this->actingAs($this->admin)->postJson(route('parent-app.invitations.bulk'), ['child_ids' => $ids])->assertJsonPath('made', 0);
    }

    public function test_slips_print_six_a_page_and_with_the_flyer(): void
    {
        $this->actingAs($this->admin)->postJson(route('parent-app.invitations.bulk'), ['child_ids' => [$this->c['kai']->id, $this->c['ben']->id]]);
        [$kai, $ben] = ParentInvite::codes()->orderBy('id')->get()->all();

        $this->actingAs($this->admin)->get(route('parent-app.invitations.print', $kai))->assertOk()
            ->assertSee('AngelNest · Family app invite codes')
            ->assertSee('Printed Tue, Nov 24 · cut along the dashed lines')
            ->assertSee('Hi Rosa!')->assertSee('Join Kai’s family app', false)
            ->assertSee($kai->formatted_code)
            ->assertSee('jordan.example.test/join')
            ->assertSee('Expires <b>Tue, Dec 8</b>', false)
            ->assertDontSee('Ada');

        $this->actingAs($this->admin)->deleteJson(route('parent-app.invitations.destroy', $ben));
        $html = $this->actingAs($this->admin)->get(route('parent-app.invitations.print-bulk', ['ids' => $kai->id.','.$ben->id]))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-slip>'), 'a stopped code is not printed');

        $this->actingAs($this->admin)->get(route('parent-app.flyer', ['codes' => 'all']))->assertOk()
            ->assertSee('data-flyer-codes', false)->assertSee($kai->formatted_code);
        $this->actingAs($this->admin)->get(route('parent-app.flyer'))->assertDontSee('data-flyer-codes', false);
    }

    public function test_a_grown_up_with_a_login_adds_the_child_with_their_password(): void
    {
        $this->p['rosa']->parentAccount()->create(['username' => 'rosa', 'password' => 'Sunflower7']);
        $code = $this->makeCode('kai', 'rosa')->json('invite.code');

        auth()->logout();
        $this->post(route('join.check'), ['code' => $code]);
        $this->get(route('join.account'))->assertSee('You already have a login')->assertSee('rosa');
        $this->post(route('join.complete'), ['password' => 'wrong-one1'])->assertSessionHasErrors('password');
        $this->post(route('join.complete'), ['password' => 'Sunflower7'])->assertRedirect(route('join.done'));
        $this->assertSame(Person::APP_ACTIVE, $this->p['rosa']->fresh()->app_status);
    }

    public function test_the_app_joins_with_a_code_and_comes_back_signed_in(): void
    {
        $code = $this->makeCode('kai', 'rosa')->json('invite.code');
        auth()->logout();

        $this->postJson(route('api.parent.join.check'), ['code' => 'ZZZZ-ZZZZ'])
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson(route('api.parent.join.check'), ['code' => strtolower($code)])->assertOk()
            ->assertExactJson(['grown_up' => 'Rosa', 'child' => 'Kai', 'room' => 'Toddler', 'existing_username' => null]);

        $this->postJson(route('api.parent.join.complete'), ['code' => $code, 'username' => 'rosa.s', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->assertNull(ParentInvite::sole()->used_at);

        $res = $this->postJson(route('api.parent.join.complete'), ['code' => $code, 'username' => 'Rosa.S', 'password' => 'Sunflower7', 'password_confirmation' => 'Sunflower7', 'device_name' => 'Pixel'])
            ->assertCreated()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('parent.account.username', 'rosa.s')
            // Straight to the children: no profile step after choosing a login.
            ->assertJsonPath('parent.account.profile_done', true)
            ->assertJsonPath('parent.cell', null);

        $this->withToken($res->json('token'))->getJson(route('api.parent.me'))->assertOk()->assertJsonPath('children.0.name', 'Kai Short');
        $this->assertSame(Person::APP_ACTIVE, $this->p['rosa']->fresh()->app_status);

        // Used: not again.
        $this->postJson(route('api.parent.join.check'), ['code' => $code])->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'This code has already been used. If that was you, sign in with your username.');
    }

    public function test_the_app_join_asks_a_grown_up_with_a_login_for_their_password(): void
    {
        $this->p['rosa']->parentAccount()->create(['username' => 'rosa', 'password' => 'Sunflower7']);
        $code = $this->makeCode('kai', 'rosa')->json('invite.code');
        auth()->logout();

        $this->postJson(route('api.parent.join.check'), ['code' => $code])->assertJsonPath('existing_username', 'rosa');
        $this->postJson(route('api.parent.join.complete'), ['code' => $code, 'password' => 'wrong-one1'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->assertSame(1, ParentInvite::sole()->attempts);
        $this->postJson(route('api.parent.join.complete'), ['code' => $code, 'password' => 'Sunflower7'])->assertCreated()->assertJsonStructure(['token']);
    }

    public function test_the_app_join_is_held_to_five_tries_a_minute(): void
    {
        foreach (range(1, 5) as $_) {
            $this->postJson(route('api.parent.join.check'), ['code' => 'ZZZZ-ZZZZ'])->assertStatus(422);
        }
        $this->postJson(route('api.parent.join.check'), ['code' => 'ZZZZ-ZZZZ'])->assertStatus(429);
    }

    private function makeCode(string $child, string $person)
    {
        return $this->actingAs($this->admin)->postJson(route('parent-app.invitations.store'), [
            'child_id' => $this->c[$child]->id,
            'person_id' => $this->p[$person]->id,
        ]);
    }

    private function child(string $first, string $last, array $extra = []): Child
    {
        static $lan = 8300;

        return Child::create($extra + ['lan' => (string) ++$lan, 'first_name' => $first, 'last_name' => $last, 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01']);
    }

    private function link(string $child, string $name, string $cell, string $rel, array $flags = []): Person
    {
        $person = Person::create(['name' => $name, 'cell' => $cell ?: null]);
        ChildPerson::create(['child_id' => $this->c[$child]->id, 'person_id' => $person->id, 'relationship' => $rel] + $flags + ['is_guardian' => true, 'gets_texts' => true]);

        return $person;
    }
}
