<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Message;
use App\Models\ParentDevice;
use App\Models\ParentNotificationPref;
use App\Models\Person;
use App\Models\User;
use App\Services\ParentPortal;
use App\Services\Texter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A new message to a family (9 Dec 2026): one chip per contact saying how
 * it reaches them, and an Urgent switch beside Send.
 *
 *  - Not urgent: the app alone, as before; nothing is texted.
 *  - Urgent: the app as usual, and a text starting "URGENT:" to every parent
 *    with Texts ticked, the App parent included. Restricted contacts never
 *    get it. The push says Urgent and gets through even with message alerts
 *    switched off.
 */
class UrgentMessageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var list<array{to: string, body: string}> */
    private array $texts = [];

    private Child $mateo;

    private Person $ana;

    private Person $jorge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-09 10:00', config('app.timezone')));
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

        $this->mateo = Child::create(['lan' => '9501', 'first_name' => 'Mateo', 'last_name' => 'Rivera', 'status' => 'Active', 'classroom' => 'PreK', 'classroom_override' => 'PreK', 'dob' => '2022-03-01']);
        $this->ana = $this->contact('Ana Rivera', '(716) 555-0101', 'Mother', appParent: true);
        $this->ana->forceFill(['app_status' => Person::APP_ACTIVE, 'app_activated_at' => now()])->save();
        $this->jorge = $this->contact('Jorge Rivera', '(716) 555-0102', 'Stepfather');
        $this->contact('Luis Rivera', '(716) 555-0103', 'Father', restriction: 'Court order');
        ParentDevice::create(['person_id' => $this->ana->id, 'push_token' => 'ExponentPushToken[ana]', 'platform' => 'ios']);
    }

    private function contact(string $name, string $cell, string $rel, bool $appParent = false, ?string $restriction = null): Person
    {
        $person = Person::create(['name' => $name, 'cell' => $cell]);
        ChildPerson::create(['child_id' => $this->mateo->id, 'person_id' => $person->id, 'relationship' => $rel, 'is_guardian' => true, 'gets_texts' => true, 'is_app_parent' => $appParent, 'restriction' => $restriction]);

        return $person;
    }

    private function send(array $extra = [])
    {
        return $this->actingAs($this->admin)->postJson(route('messages.store'), $extra + [
            'to' => 'family', 'child_id' => $this->mateo->id, 'via' => 'app', 'kind' => 'room',
            'body' => 'Mateo is not feeling well and needs to go home. Please call us.',
        ]);
    }

    public function test_the_family_picker_gives_one_chip_per_contact(): void
    {
        $people = $this->actingAs($this->admin)->getJson(route('messages.search', ['q' => 'Mateo']))->assertOk()->json('children.0.people');

        $this->assertSame([
            ['name' => 'Ana Rivera', 'rel' => 'Mother', 'state' => 'app', 'texts' => true],
            ['name' => 'Jorge Rivera', 'rel' => 'Stepfather', 'state' => 'none', 'texts' => true],
            ['name' => 'Luis Rivera', 'rel' => 'Father', 'state' => 'never', 'texts' => false],
        ], $people);
    }

    public function test_the_page_has_the_chips_and_the_urgent_switch(): void
    {
        $this->actingAs($this->admin)->get(route('messages.index'))->assertOk()
            ->assertSee('data-fam-app', false)
            ->assertSee('data-urgent', false)
            ->assertSee('Office only. Teachers can’t see it', false);
    }

    public function test_send_for_a_family_not_on_the_app_opens_a_set_up_pop_up(): void
    {
        $this->actingAs($this->admin)->get(route('messages.index'))->assertOk()
            ->assertSee('data-app-setup', false)
            ->assertSee('The parent app isn’t set up yet', false)
            ->assertSee('data-app-setup-link', false)
            ->assertSee('needsSetup()', false);

        // The pop-up's link: the child's record, on its app set-up pop-up.
        $this->ana->forceFill(['app_status' => Person::APP_INVITED, 'app_activated_at' => null])->save();
        $this->actingAs($this->admin)->get(route('messages.index', ['child' => $this->mateo->id]))
            ->assertRedirect(route('children.show', $this->mateo))
            ->assertSessionHas('messageBlocked');
    }

    public function test_a_message_that_is_not_urgent_goes_to_the_app_alone(): void
    {
        $this->send()->assertOk();

        $this->assertSame([], $this->texts);
        $message = Message::sole();
        $this->assertFalse($message->urgent);
        $this->assertSame(1, $message->delivered);
        Http::assertSent(fn ($r) => collect($r->data())->contains(fn ($m) => ($m['to'] ?? null) === 'ExponentPushToken[ana]' && ! str_starts_with($m['title'], 'Urgent')));
    }

    public function test_an_urgent_message_goes_to_the_app_and_is_texted_to_every_parent_with_texts_ticked(): void
    {
        $this->send(['urgent' => true])->assertOk()->assertJson(['summary' => '2 delivered · 1 skipped']);

        // Ana (the App parent) and Jorge are texted; Luis is restricted and never is.
        $this->assertSame(['+17165550101', '+17165550102'], array_column($this->texts, 'to'));
        $this->assertStringStartsWith('URGENT: Mateo is not feeling well', $this->texts[0]['body']);

        $message = Message::sole();
        $this->assertTrue($message->urgent);
        $this->assertSame(['Ana Rivera', 'Jorge Rivera'], array_column($message->sent_to, 'name'));
        $this->assertSame(['Luis Rivera'], array_column($message->skipped, 'name'));
        // The stored message reads as typed; only the text carries the prefix.
        $this->assertStringStartsWith('Mateo is not feeling well', $message->body);

        Http::assertSent(fn ($r) => collect($r->data())->contains(fn ($m) => ($m['to'] ?? null) === 'ExponentPushToken[ana]' && str_starts_with($m['title'], 'Urgent · Mateo')));

        // The office sees it marked in the conversation, and so does the app.
        $thread = $this->actingAs($this->admin)->getJson(route('messages.show', $message->thread_id))->assertOk()->json();
        $this->assertTrue($thread['msgs'][0]['urgent']);
        $this->assertTrue(app(ParentPortal::class)->messageJson($message, $message->thread, $this->ana)['urgent']);
    }

    public function test_an_urgent_push_gets_through_with_message_alerts_switched_off(): void
    {
        ParentNotificationPref::create(['person_id' => $this->ana->id, 'messages' => false]);

        $this->send()->assertOk();
        Http::assertNothingSent();

        $this->send(['urgent' => true])->assertOk();
        Http::assertSent(fn ($r) => collect($r->data())->contains(fn ($m) => ($m['to'] ?? null) === 'ExponentPushToken[ana]'));
    }

    public function test_urgent_reaches_a_family_nobody_has_set_the_app_up_for(): void
    {
        $this->ana->forceFill(['app_status' => Person::APP_INVITED, 'app_activated_at' => null])->save();

        $this->send()->assertStatus(422)->assertJson(['error' => 'no_reachable_recipients']);
        $this->assertSame(0, Message::count());

        $this->send(['urgent' => true])->assertOk()->assertJson(['summary' => '2 delivered · 1 skipped']);
        $this->assertCount(2, $this->texts);
    }

    /**
     * Urgent on a reply too (Jordan, 23 Dec 2026): the switch beside Send in
     * a conversation, and the same delivery as an urgent new message.
     */
    public function test_a_reply_can_be_urgent_and_is_texted_like_a_new_urgent_message(): void
    {
        $this->send()->assertOk();
        $thread = Message::sole()->thread_id;
        $this->assertSame([], $this->texts);

        $this->actingAs($this->admin)->get(route('messages.index'))->assertOk()
            ->assertSee('data-reply-urgent', false)
            ->assertSee('urgent: this.replyUrgent', false);

        // An ordinary reply is not urgent.
        $this->actingAs($this->admin)->postJson(route('messages.reply', $thread), ['body' => 'Any news?'])->assertOk();
        $this->assertFalse(Message::latest('id')->first()->urgent);
        $sentBefore = count($this->texts);

        // Urgent: Ana and Jorge texted with URGENT:, Luis (restricted) never.
        $data = $this->actingAs($this->admin)->postJson(route('messages.reply', $thread), ['body' => 'Please call the office now.', 'urgent' => true])->assertOk()->json();
        $texts = array_slice($this->texts, $sentBefore);
        $this->assertSame(['+17165550101', '+17165550102'], array_column($texts, 'to'));
        $this->assertStringStartsWith('URGENT: Please call the office now.', $texts[0]['body']);

        $message = Message::latest('id')->first();
        $this->assertTrue($message->urgent);
        $this->assertSame($thread, $message->thread_id, 'the reply stays in the same conversation');
        $this->assertSame(['Luis Rivera'], array_column($message->skipped, 'name'));
        $this->assertTrue(end($data['msgs'])['urgent']);
    }
}
