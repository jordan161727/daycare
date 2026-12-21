<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Message;
use App\Models\ParentDevice;
use App\Models\Person;
use App\Models\User;
use App\Services\Texter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "Message parents" on a child goes to the app (27 Nov 2026).
 *
 *  - The family counts as reachable when the child's App parent has joined
 *    the app — a parent who joined with an invite code and has no cell too.
 *  - Nobody on the app: the button asks first and says why — nobody on the
 *    record, or the App parent not set up — with the Family app page's own
 *    invite steps for a director, and "ask the office" for a teacher.
 *  - Sending is checked again on the server. Through the app it is a push
 *    and nothing is texted; a text goes only when "Send as text instead"
 *    is chosen.
 */
class MessageParentsGateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $teacher;

    /** @var list<array{to: string, body: string}> */
    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-27 10:00', config('app.timezone')));
        config(['daycare.parent_app.push_driver' => 'expo']);
        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok']]])]);

        $texts = &$this->texts;
        $this->app->instance(Texter::class, new class($texts) extends Texter
        {
            public function __construct(private array &$log) {}

            public function send(string $from, string $to, string $body, array $mediaUrls = []): bool
            {
                $this->log[] = ['to' => $to, 'body' => $body];

                return true;
            }

            public function sendSecret(string $from, string $to, string $body, string $logBody): bool
            {
                $this->log[] = ['to' => $to, 'body' => $body];

                return true;
            }
        });

        $this->admin = User::create(['name' => 'Ray Director', 'email' => 'ray@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->teacher = User::create(['name' => 'Mary Jo', 'email' => 'maryjo@example.com', 'password' => 'password', 'role' => 'teacher', 'employment' => 'FT', 'classroom' => 'Toddler']);
    }

    /* ------------------------------------------------ nobody on the record */

    public function test_a_child_with_nobody_on_file_is_blocked_as_no_contacts(): void
    {
        $child = $this->child('Ava', 'Stone');

        $this->actingAs($this->admin)->getJson(route('messages.check', ['child_id' => $child->id]))
            ->assertOk()
            ->assertJson(['status' => 'blocked', 'reason' => 'no_contacts', 'contacts' => []]);

        // Straight to Messages: sent back to the child, which says why.
        $this->actingAs($this->admin)->get(route('messages.index', ['child' => $child->id]))
            ->assertRedirect(route('children.show', $child))
            ->assertSessionHas('messageBlocked', 'no_contacts');
    }

    /* --------------------------------------- people on file, nobody on the app */

    public function test_parents_on_file_but_nobody_on_the_app_is_blocked_with_the_invite_steps(): void
    {
        $child = $this->child('Ben', 'Ortiz');
        $mom = $this->parent($child, 'Lena Ortiz', '(716) 555-0101', 'Mother');

        $this->actingAs($this->admin)->getJson(route('messages.check', ['child_id' => $child->id]))
            ->assertOk()
            ->assertJsonPath('status', 'blocked')
            ->assertJsonPath('reason', 'app_not_setup')
            ->assertJsonPath('contacts.0.name', 'Lena Ortiz')
            ->assertJsonPath('contacts.0.appParent', true)
            ->assertJsonPath('contacts.0.badge', 'Not invited')
            // Set up by the director with a code — nothing by text, even with a cell.
            ->assertJsonPath('actions.0.key', 'code')
            ->assertJsonPath('actions.0.label', 'Generate invite code')
            ->assertJsonCount(1, 'actions')
            ->assertJsonMissingPath('text');

        // An earlier texted invite still shows as where they are; the step is still a code.
        $this->actingAs($this->admin)->postJson(route('parent-app.invite', $child))->assertOk();
        $this->assertSame(Person::APP_INVITED, $mom->fresh()->app_status);

        $this->actingAs($this->admin)->getJson(route('messages.check', ['child_id' => $child->id]))
            ->assertJsonPath('contacts.0.badge', 'Invite sent Nov 27')
            ->assertJsonPath('actions.0.label', 'Generate invite code');

        // The code from the pop-up is the Family app page's own; then it's "Show code".
        $this->actingAs($this->admin)->postJson(route('parent-app.invitations.store'), ['child_id' => $child->id, 'person_id' => $mom->id])->assertOk();
        $this->actingAs($this->admin)->getJson(route('messages.check', ['child_id' => $child->id]))
            ->assertJsonPath('contacts.0.badge', 'Invite code ready · expires Dec 11')
            ->assertJsonPath('actions.0.label', 'Show code');
    }

    public function test_an_expired_invite_says_so(): void
    {
        $child = $this->child('Cal', 'Reed');
        $this->parent($child, 'Nora Reed', '(716) 555-0102', 'Mother');
        $this->actingAs($this->admin)->postJson(route('parent-app.invite', $child))->assertOk();

        $this->travel(30)->days();

        $this->actingAs($this->admin)->getJson(route('messages.check', ['child_id' => $child->id]))
            ->assertJsonPath('reason', 'app_not_setup')
            ->assertJsonPath('contacts.0.badge', 'Invite expired');
    }

    public function test_a_teacher_sees_why_but_cannot_invite(): void
    {
        $child = $this->child('Dev', 'Shah');
        $this->parent($child, 'Asha Shah', '(716) 555-0103', 'Mother');

        $this->actingAs($this->teacher)->getJson(route('messages.check', ['child_id' => $child->id]))
            ->assertOk()
            ->assertJsonPath('reason', 'app_not_setup')
            ->assertJsonPath('canInvite', false)
            ->assertJsonPath('actions', []);

        $this->actingAs($this->teacher)->postJson(route('parent-app.invite', $child))->assertForbidden();
    }

    public function test_a_parent_with_no_cell_is_offered_a_code_not_a_text(): void
    {
        $child = $this->child('Eli', 'Ward');
        // Not picked yet — with no cell nobody can be — but she is who gets the code.
        $this->parent($child, 'Tess Ward', null, 'Mother');

        $this->actingAs($this->admin)->getJson(route('messages.check', ['child_id' => $child->id]))
            ->assertJsonPath('reason', 'app_not_setup')
            ->assertJsonPath('contacts.0.appParent', true)
            ->assertJsonPath('contacts.0.badge', 'Not invited')
            ->assertJsonPath('actions.0.key', 'code')
            ->assertJsonPath('actions.0.label', 'Generate invite code')
            ->assertJsonCount(1, 'actions');
    }

    /* ---------------------------------------------------- on the app */

    public function test_a_family_on_the_app_opens_the_message_with_only_the_app_parent(): void
    {
        $child = $this->child('Fay', 'Lowe');
        $this->parent($child, 'June Lowe', '(716) 555-0104', 'Mother', appParent: true, joined: true);
        $this->parent($child, 'Sam Lowe', '(716) 555-0105', 'Father');

        $this->actingAs($this->admin)->getJson(route('messages.check', ['child_id' => $child->id]))
            ->assertJson(['status' => 'ok', 'compose' => route('messages.index', ['child' => $child->id])])
            ->assertJsonPath('contacts.0.name', 'June Lowe');

        $page = $this->actingAs($this->admin)->get(route('messages.index', ['child' => $child->id]))->assertOk();
        $start = $page->viewData('startWith');
        $this->assertSame('app', $start['via']);
        $this->assertSame('June Lowe (Mother)', $start['app']);
        $this->assertSame(1, $start['onApp']);
    }

    public function test_sending_through_the_app_pushes_and_texts_nobody(): void
    {
        $child = $this->child('Gus', 'Hart');
        $mom = $this->parent($child, 'Ivy Hart', '(716) 555-0106', 'Mother', appParent: true, joined: true);
        $this->parent($child, 'Ned Hart', '(716) 555-0107', 'Father');
        ParentDevice::create(['person_id' => $mom->id, 'push_token' => 'ExponentPushToken[ivy]', 'platform' => 'ios']);

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'child_id' => $child->id, 'body' => 'Gus had a great day'])
            ->assertOk()
            ->assertJsonPath('summary', '1 delivered · 1 skipped');

        $this->assertSame([], $this->texts);
        $message = Message::sole();
        $this->assertSame([['name' => 'Ivy Hart', 'rel' => 'Mother']], $message->sent_to);
        $this->assertSame('not the app parent', $message->skipped[0]['why']);
        Http::assertSent(fn ($r) => collect($r->data())->contains(fn ($m) => ($m['to'] ?? null) === 'ExponentPushToken[ivy]'));
    }

    public function test_sending_with_nobody_on_the_app_is_refused_and_never_turns_into_a_text(): void
    {
        $child = $this->child('Hal', 'Penn');
        $this->parent($child, 'Rosa Penn', '(716) 555-0108', 'Mother');

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'child_id' => $child->id, 'body' => 'Hello'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'no_reachable_recipients');

        $this->assertSame(0, Message::count());
        $this->assertSame([], $this->texts);
    }

    public function test_send_as_text_instead_texts_as_before(): void
    {
        $child = $this->child('Ida', 'Cole');
        $this->parent($child, 'Mae Cole', '(716) 555-0109', 'Mother');

        $this->actingAs($this->admin)->get(route('messages.index', ['child' => $child->id, 'via' => 'text']))->assertOk();

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'child_id' => $child->id, 'via' => 'text', 'body' => 'Hello'])
            ->assertOk();

        $this->assertSame('+17165550109', $this->texts[0]['to']);
        $this->assertStringContainsString('Hello', $this->texts[0]['body']);
    }

    public function test_a_parent_who_joined_with_a_code_and_has_no_cell_can_be_messaged_and_replied_to(): void
    {
        $child = $this->child('Jo', 'Vance');
        $this->parent($child, 'Trina Vance', null, 'Mother', appParent: true, joined: true);

        $this->actingAs($this->admin)->getJson(route('messages.check', ['child_id' => $child->id]))->assertJsonPath('status', 'ok');

        $thread = $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'child_id' => $child->id, 'body' => 'Hi Trina'])
            ->assertOk()->json('thread_id');

        // A reply in the conversation goes the same way: nobody to text, so the app.
        $this->actingAs($this->admin)->postJson(route('messages.reply', $thread), ['body' => 'One more thing'])->assertOk();

        $this->assertSame(2, Message::count());
        $this->assertSame([], $this->texts);
    }

    /* ---------------------------------------------------- the child page */

    public function test_the_child_page_marks_the_button_until_the_family_is_on_the_app(): void
    {
        $child = $this->child('Kai', 'Moss');
        $this->parent($child, 'Lia Moss', '(716) 555-0110', 'Mother');

        $this->actingAs($this->admin)->get(route('children.show', $child))
            ->assertOk()
            ->assertSee('data-message-parents', false)
            ->assertSee('data-message-warning', false)
            ->assertSee('title="Parent app not set up"', false)
            ->assertSee('data-message-modal', false);

        Person::where('name', 'Lia Moss')->first()->forceFill(['app_status' => Person::APP_ACTIVE, 'app_activated_at' => now()])->save();

        $this->actingAs($this->admin)->get(route('children.show', $child))
            ->assertOk()
            ->assertSee('data-message-parents', false)
            ->assertDontSee('data-message-warning', false);
    }

    public function test_the_child_page_opens_the_pop_up_after_being_sent_back(): void
    {
        $child = $this->child('Lux', 'Bell');

        $this->actingAs($this->admin)->withSession(['messageBlocked' => 'no_contacts'])->get(route('children.show', $child))
            ->assertOk()
            ->assertSee("blocked: 'no_contacts'", false)
            ->assertSee('title="No parent on record"', false);
    }

    /* ---------------------------------------------------------------- */

    private function child(string $first, string $last): Child
    {
        static $lan = 9400;

        return Child::create(['lan' => (string) ++$lan, 'first_name' => $first, 'last_name' => $last, 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01']);
    }

    private function parent(Child $child, string $name, ?string $cell, string $rel, bool $appParent = false, bool $joined = false): Person
    {
        $person = Person::create(['name' => $name, 'cell' => $cell]);
        ChildPerson::create(['child_id' => $child->id, 'person_id' => $person->id, 'relationship' => $rel, 'is_guardian' => true, 'gets_texts' => true, 'is_app_parent' => $appParent]);

        if ($joined) {
            $person->forceFill(['app_status' => Person::APP_ACTIVE, 'app_activated_at' => now()])->save();
        }

        return $person;
    }
}
