<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\MessageThread;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Models\User;
use App\Services\AppParent;
use App\Services\ParentAlerts;
use App\Services\ParentAppRoster;
use App\Services\ParentPortal;
use App\Services\Texter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * One parent a child uses the AngelNest app (24 Nov 2026): the App parent,
 * picked on the child's Family. Texts are unchanged — both parents still
 * get Messages. Nothing is set on deploy: one parent with Texts is the App
 * parent without a pick; two or more wait for the office.
 */
class AppParentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Child $aariz;

    private Person $maria;

    private Person $omar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-24 10:00', config('app.timezone')));
        $this->app->instance(Texter::class, new class extends Texter
        {
            public function send(string $from, string $to, string $body, array $mediaUrls = []): bool { return true; }

            public function sendSecret(string $from, string $to, string $body, string $logBody): bool { return true; }
        });

        $this->admin = User::create(['name' => 'Dana Reyes', 'email' => 'dana@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->aariz = Child::create(['lan' => '8801', 'first_name' => 'Aariz', 'last_name' => 'Alam', 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01']);
        $this->maria = $this->parent('Maria Alam', '(555) 555-0134', 'Mother');
        $this->omar = $this->parent('Omar Alam', '(555) 555-0177', 'Father');
    }

    public function test_two_parents_with_texts_and_no_pick_means_nobody_uses_the_app_yet(): void
    {
        $this->assertSame(AppParent::PICK, AppParent::of(AppParent::linksOf($this->aariz->id))['state']);
        $portal = app(ParentPortal::class);
        $this->assertNull($portal->personForPhone('5555550134'));
        $this->assertNull($portal->personForPhone('5555550177'));

        $this->actingAs($this->admin)->get(route('children.show', $this->aariz))
            ->assertOk()
            ->assertSee('Pick the app parent: 2 people have Texts and a mobile', false)
            ->assertSee('Make app parent');

        // One row for Aariz on the Parent app page, offering both.
        $rows = app(ParentAppRoster::class)->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('Pick the app parent — 2 could use it', $rows[0]['problem']['text']);
        $this->actingAs($this->admin)->get(route('parent-app.index'))
            ->assertSee('Maria Alam · Mother')
            ->assertSee('Omar Alam · Father');
    }

    public function test_one_parent_with_texts_is_the_app_parent_without_a_pick(): void
    {
        ChildPerson::where('person_id', $this->omar->id)->update(['gets_texts' => false]);

        $this->assertSame(AppParent::ONLY, AppParent::of(AppParent::linksOf($this->aariz->id))['state']);
        $this->assertSame($this->maria->id, app(ParentPortal::class)->personForPhone('5555550134')?->id);
        // Nothing was written.
        $this->assertSame(0, ChildPerson::where('is_app_parent', true)->count());

        // Omar is not on the Parent app page at all: the other parent of a child.
        $this->assertArrayNotHasKey('Omar Alam', app(ParentAppRoster::class)->rows()->keyBy('name')->all());
    }

    public function test_making_an_app_parent_lets_them_in_and_keeps_the_other_out(): void
    {
        $this->actingAs($this->admin)->post(route('children.people.app-parent', [$this->aariz, $this->maria]))
            ->assertRedirect(route('children.show', $this->aariz).'#family')
            ->assertSessionHas('success', 'Maria Alam is now the app parent for Aariz.');

        $portal = app(ParentPortal::class);
        $this->assertSame($this->maria->id, $portal->personForPhone('5555550134')?->id);
        $this->assertNull($portal->personForPhone('5555550177'));
        $this->assertDatabaseHas('activity_log', ['event' => 'app_parent', 'subject_id' => $this->aariz->id]);

        // Both still get texts; only Maria hears from the app.
        $this->assertTrue(ChildPerson::where('person_id', $this->omar->id)->value('gets_texts'));
        $thread = MessageThread::create(['kind' => MessageThread::ROOM, 'child_id' => $this->aariz->id, 'classroom' => 'Toddler']);
        $this->assertSame([$this->maria->id], $portal->audience($thread));

        // Moving it: Omar now, Maria out.
        $this->actingAs($this->admin)->post(route('children.people.app-parent', [$this->aariz, $this->omar]));
        $this->assertSame(1, ChildPerson::where('child_id', $this->aariz->id)->where('is_app_parent', true)->count());
        $this->assertNull($portal->personForPhone('5555550134'));
        $this->assertSame($this->omar->id, $portal->personForPhone('5555550177')?->id);
        $this->assertStringContainsString('(was Maria Alam)', \DB::table('activity_log')->where('event', 'app_parent')->latest('id')->value('text'));
    }

    public function test_making_an_app_parent_ticks_their_texts_and_a_restricted_contact_cannot_be_one(): void
    {
        ChildPerson::where('person_id', $this->omar->id)->update(['gets_texts' => false]);
        $this->actingAs($this->admin)->post(route('children.people.app-parent', [$this->aariz, $this->omar]));
        $this->assertTrue(ChildPerson::where('person_id', $this->omar->id)->value('gets_texts'));
        $this->assertTrue(AppParent::is($this->aariz->id, $this->omar->id));

        ChildPerson::where('person_id', $this->maria->id)->update(['restriction' => 'Court order']);
        $this->actingAs($this->admin)->post(route('children.people.app-parent', [$this->aariz, $this->maria]))
            ->assertSessionHas('error', 'Maria Alam is a restricted contact and can’t be the app parent.');
        $this->assertTrue(AppParent::is($this->aariz->id, $this->omar->id));
    }

    public function test_the_first_message_invites_only_the_app_parent(): void
    {
        AppParent::set($this->aariz, $this->maria, $this->admin);

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'via' => 'text', 'child_id' => $this->aariz->id, 'body' => 'Hello'])->assertOk();

        $this->assertSame([$this->maria->id], ParentInvite::pluck('person_id')->all());
        $this->assertSame(Person::APP_NOT_INVITED, $this->omar->fresh()->app_status);
        // Daily-report pushes go to the App parent only.
        $this->assertSame([], array_diff(app(ParentAlerts::class)->familyOf($this->aariz->id), [$this->maria->id]));
    }

    public function test_teachers_cannot_pick_and_see_no_button(): void
    {
        $teacher = User::create(['name' => 'Tia Teacher', 'email' => 'tia@example.com', 'password' => 'password', 'role' => 'teacher', 'classroom' => 'Toddler', 'classrooms' => ['Toddler']]);

        $this->actingAs($teacher)->post(route('children.people.app-parent', [$this->aariz, $this->maria]))->assertForbidden();
        $this->assertSame(0, ChildPerson::where('is_app_parent', true)->count());
        $this->actingAs($teacher)->get(route('children.show', $this->aariz))
            ->assertOk()
            ->assertDontSee('Make app parent')
            ->assertSee('Ask the director to choose.');
    }

    private function parent(string $name, string $cell, string $rel): Person
    {
        $p = Person::create(['name' => $name, 'cell' => $cell]);
        ChildPerson::create(['child_id' => $this->aariz->id, 'person_id' => $p->id, 'relationship' => $rel, 'is_guardian' => true, 'gets_texts' => true]);

        return $p;
    }
}
