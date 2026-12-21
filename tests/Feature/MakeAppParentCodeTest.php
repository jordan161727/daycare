<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Models\User;
use App\Services\Texter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "Make app parent" on a child's Pick-up & contacts pops up the invite code
 * (Jordan, 10 Dec 2026, as before the new record page): one click picks the
 * parent and answers with the code they join the app with.
 */
class MakeAppParentCodeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Child $child;

    private Person $mum;

    private Person $dad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 10:00', config('app.timezone')));
        $this->app->instance(Texter::class, new class extends Texter
        {
            public function send(string $from, string $to, string $body, array $mediaUrls = []): bool { return true; }

            public function sendSecret(string $from, string $to, string $body, string $logBody): bool { return true; }
        });

        $this->admin = User::create(['name' => 'Dana Reyes', 'email' => 'dana@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->child = Child::create(['lan' => '8401', 'first_name' => 'Adyan', 'last_name' => 'Khan', 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01']);
        // Two who could: nobody is the app parent until one is picked.
        $this->mum = $this->link('Tamanna Khan', '(555) 555-7035', 'Mother');
        $this->dad = $this->link('Amir Khan', '(555) 555-9884', 'Father', ['gets_texts' => false]);
    }

    public function test_make_app_parent_picks_them_and_answers_with_a_code(): void
    {
        $res = $this->actingAs($this->admin)->postJson($this->url($this->dad))
            ->assertOk()
            ->assertJsonPath('message', 'Amir Khan is now the app parent for Adyan.')
            ->assertJsonPath('invite.title', 'Amir Khan for Adyan')
            ->assertJsonPath('invite.status', 'active');

        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $res->json('invite.code'));
        $this->assertNotEmpty($res->json('invite.urls.print'));

        $link = ChildPerson::where('person_id', $this->dad->id)->first();
        $this->assertTrue((bool) $link->is_app_parent);
        $this->assertTrue((bool) $link->gets_texts, 'the app parent has Texts ticked');
        $this->assertFalse((bool) ChildPerson::where('person_id', $this->mum->id)->first()->is_app_parent);
        $this->assertSame(1, ParentInvite::codes()->active()->where('person_id', $this->dad->id)->count());
    }

    public function test_asking_again_shows_the_same_code_rather_than_cancelling_it(): void
    {
        $first = $this->actingAs($this->admin)->postJson($this->url($this->mum))->assertOk()->json('invite.code');

        $this->actingAs($this->admin)->postJson($this->url($this->mum))
            ->assertOk()
            ->assertJsonPath('message', null)
            ->assertJsonPath('invite.code', $first);

        $this->assertSame(1, ParentInvite::codes()->where('person_id', $this->mum->id)->count());
    }

    public function test_a_parent_already_on_the_app_needs_no_code(): void
    {
        $this->mum->forceFill(['app_status' => Person::APP_ACTIVE, 'app_activated_at' => now()])->save();

        $this->actingAs($this->admin)->postJson($this->url($this->mum))
            ->assertOk()
            ->assertJsonPath('invite', null)
            // Already the app parent (the only one with Texts), so no "is now" line.
            ->assertJsonPath('message', 'Tamanna Khan already uses the app — no code needed.');

        $this->assertSame(0, ParentInvite::codes()->count());
    }

    public function test_a_restricted_contact_is_refused(): void
    {
        ChildPerson::where('person_id', $this->dad->id)->update(['restriction' => 'Court order']);

        $this->actingAs($this->admin)->postJson($this->url($this->dad))->assertStatus(422);
        $this->assertSame(0, ParentInvite::codes()->count());
    }

    public function test_a_teacher_cannot(): void
    {
        $teacher = User::create(['name' => 'Mary Jo', 'email' => 'mj@example.com', 'password' => 'password', 'role' => 'teacher', 'classroom' => 'Toddler']);

        $this->actingAs($teacher)->postJson($this->url($this->mum))->assertForbidden();
        $this->assertSame(0, ParentInvite::codes()->count());
    }

    public function test_the_page_has_the_buttons_and_the_pop_up(): void
    {
        $js = fn (Person $p) => str_replace('/', '\/', $this->url($p));

        // Tamanna is the app parent (the only one with Texts) and not joined:
        // her badge and an Invite code button; Amir gets Make app parent.
        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertOk()
            ->assertSee('data-invite-modal', false)
            ->assertSee('data-app-parent', false)
            ->assertSee('data-invite-code', false)
            ->assertSee($js($this->mum), false)
            ->assertSee('data-make-app-parent', false)
            ->assertSee($js($this->dad), false)
            // Amir's button knows Tamanna has it, so it asks before switching.
            ->assertSee('data-swap-modal', false)
            ->assertSee('Only 1 parent can use the app')
            ->assertSee("makeAppParent('".$js($this->dad)."', 'Amir Khan', 'Tamanna Khan', false)", false);

        // Once she has joined, no Invite code button.
        $this->mum->forceFill(['app_status' => Person::APP_ACTIVE, 'app_activated_at' => now()])->save();
        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee('data-app-parent', false)
            ->assertDontSee('data-invite-code', false);
    }

    /**
     * The whole way round: Make app parent → the code → the parent joins in
     * the app → what the parent and the office see after.
     */
    public function test_the_parent_joins_with_the_popped_up_code(): void
    {
        $code = $this->actingAs($this->admin)->postJson($this->url($this->dad))->assertOk()->json('invite.code');
        auth()->logout();

        // In the app: the code is checked, then a login chosen.
        $this->postJson(route('api.parent.join.check'), ['code' => $code])->assertOk()
            ->assertJsonPath('grown_up', 'Amir')->assertJsonPath('child', 'Adyan');

        $join = $this->postJson(route('api.parent.join.complete'), ['code' => $code, 'username' => 'amir.k', 'password' => 'Sunflower7', 'password_confirmation' => 'Sunflower7', 'device_name' => 'iPhone'])
            ->assertCreated()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('parent.account.username', 'amir.k');

        // Signed in, and sees Adyan.
        $this->withToken($join->json('token'))->getJson(route('api.parent.me'))->assertOk()
            ->assertJsonPath('children.0.name', 'Adyan Khan');

        // On the app now; the code is used up.
        $this->assertSame(Person::APP_ACTIVE, $this->dad->fresh()->app_status);
        $this->assertNotNull(ParentInvite::codes()->where('person_id', $this->dad->id)->sole()->used_at);
        $this->app['auth']->forgetGuards();
        $this->postJson(route('api.parent.join.check'), ['code' => $code])->assertStatus(422);

        // Next time: username and password, no code.
        $this->app['auth']->forgetGuards();
        $this->postJson(route('api.parent.login.password'), ['login' => 'amir.k', 'password' => 'Sunflower7', 'device_name' => 'iPhone'])->assertOk();

        // The office: App parent, no Invite code button, no code to make.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin)->get(route('children.show', $this->child))
            ->assertSee('data-app-parent', false)
            ->assertDontSee('data-invite-code', false);
        $this->travel(31)->seconds(); // a deliberate repeat, not a double click (see SendOnce)
        $this->actingAs($this->admin)->postJson($this->url($this->dad))->assertOk()
            ->assertJsonPath('invite', null)
            ->assertJsonPath('message', 'Amir Khan already uses the app — no code needed.');

        // Message parents goes straight to the message, and it reaches him in the app.
        $this->actingAs($this->admin)->getJson(route('messages.check', ['child_id' => $this->child->id]))->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('contacts.0.name', 'Amir Khan');
    }

    private function url(Person $person): string
    {
        return route('children.people.invite-code', [$this->child, $person]);
    }

    private function link(string $name, string $cell, string $rel, array $flags = []): Person
    {
        $person = Person::create(['name' => $name, 'cell' => $cell]);
        ChildPerson::create($flags + ['child_id' => $this->child->id, 'person_id' => $person->id, 'relationship' => $rel, 'is_guardian' => true, 'gets_texts' => true]);

        return $person;
    }
}
