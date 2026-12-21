<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Message;
use App\Models\MessageThread;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Models\User;
use App\Services\Texter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * QA 15 Dec 2026, item 6: an announcement went out twice. One click, one
 * send — for announcements, replies, invites and invite codes. A second
 * identical request within 30 seconds, or one carrying a key already used,
 * gets the first answer back and sends nothing. A refused send can be retried.
 */
class SendOnceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Child $ava;

    private Person $rosa;

    public int $texts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-14 09:00', config('app.timezone')));

        $test = $this;
        $this->app->instance(Texter::class, new class($test) extends Texter
        {
            public function __construct(private $test) {}

            public function send(string $from, string $to, string $body, array $mediaUrls = []): bool { $this->test->texts++; return true; }

            public function sendSecret(string $from, string $to, string $body, string $logBody): bool { $this->test->texts++; return true; }
        });

        $this->admin = User::create(['name' => 'Dana Reyes', 'email' => 'dana@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->ava = Child::create(['lan' => '1001', 'first_name' => 'Ava', 'last_name' => 'Cruz', 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01']);
        $this->rosa = Person::create(['name' => 'Rosa Cruz', 'cell' => '(716) 555-0102']);
        ChildPerson::create(['child_id' => $this->ava->id, 'person_id' => $this->rosa->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true]);
    }

    public function test_the_same_announcement_twice_in_a_row_goes_out_once(): void
    {
        $send = ['to' => 'everyone', 'body' => 'Closed Monday for staff training.'];

        $first = $this->actingAs($this->admin)->postJson(route('messages.store'), $send)->assertOk();
        $sent = $this->texts;
        $this->assertGreaterThan(0, $sent);
        $second = $this->actingAs($this->admin)->postJson(route('messages.store'), $send)->assertOk();

        $this->assertSame(1, Message::count());
        $this->assertSame(1, MessageThread::count());
        $this->assertSame($sent, $this->texts);
        $this->assertSame($first->json('thread_id'), $second->json('thread_id'));
        $second->assertHeader('X-Send-Once', 'replayed');

        // Half a minute on, the same words are a new announcement.
        $this->travel(31)->seconds();
        $this->actingAs($this->admin)->postJson(route('messages.store'), $send)->assertOk();
        $this->assertSame(2, Message::count());
    }

    public function test_a_page_key_holds_for_ten_minutes_and_a_new_draft_gets_through(): void
    {
        $send = ['to' => 'everyone', 'body' => 'Picture day Friday.', '_idem' => 'draft-1'];

        $this->actingAs($this->admin)->postJson(route('messages.store'), $send)->assertOk();
        $this->travel(5)->minutes();
        $this->actingAs($this->admin)->postJson(route('messages.store'), $send)->assertOk()->assertHeader('X-Send-Once', 'replayed');
        $this->assertSame(1, Message::count());

        // The page takes a new key after a send: the same words again are sent.
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['_idem' => 'draft-2'] + $send)->assertOk();
        $this->assertSame(2, Message::count());
    }

    public function test_a_second_send_while_the_first_is_still_running_is_refused(): void
    {
        $send = ['to' => 'everyone', 'body' => 'Snow day.', '_idem' => 'draft-9'];
        $key = sha1($this->admin->id.'|messages.store|[]|draft-9');
        Cache::lock('send-once:lock:'.$key, 600)->get();

        $this->actingAs($this->admin)->postJson(route('messages.store'), $send)
            ->assertStatus(409)->assertJsonPath('message', 'Already sending — wait a moment.');
        $this->assertSame(0, Message::count());
    }

    public function test_a_reply_clicked_twice_is_sent_once(): void
    {
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'via' => 'text', 'child_id' => $this->ava->id, 'body' => 'Hi Rosa'])->assertOk();
        $thread = MessageThread::sole();

        $this->actingAs($this->admin)->postJson(route('messages.reply', $thread), ['body' => 'See you at 5', '_idem' => 'r1'])->assertOk();
        $this->actingAs($this->admin)->postJson(route('messages.reply', $thread), ['body' => 'See you at 5', '_idem' => 'r1'])->assertOk();

        $this->assertSame(2, $thread->messages()->count());
    }

    public function test_a_refused_send_can_be_tried_again(): void
    {
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'everyone', '_idem' => 'k'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'everyone', '_idem' => 'k'])->assertStatus(422)->assertHeaderMissing('X-Send-Once');
    }

    public function test_a_send_sent_back_with_an_error_can_be_sent_again_once_fixed(): void
    {
        $leo = Child::create(['lan' => '1002', 'first_name' => 'Leo', 'last_name' => 'Shah', 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01']);
        $this->actingAs($this->admin)->post(route('parent-app.invite', ['child' => $leo->lan]))->assertSessionHas('error');

        $priya = Person::create(['name' => 'Priya Shah', 'cell' => '(716) 555-0201']);
        ChildPerson::create(['child_id' => $leo->id, 'person_id' => $priya->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true]);

        $this->actingAs($this->admin)->post(route('parent-app.invite', ['child' => $leo->lan]))
            ->assertSessionHas('success', 'Invite sent to Priya Shah for Leo.');
    }

    public function test_an_invite_and_an_invite_code_are_each_made_once(): void
    {
        $this->actingAs($this->admin)->post(route('parent-app.invite', ['child' => $this->ava->lan]))->assertRedirect();
        $this->actingAs($this->admin)->post(route('parent-app.invite', ['child' => $this->ava->lan]))->assertRedirect();
        $this->assertSame(1, ParentInvite::where('kind', '!=', 'code')->count());
        $this->assertSame(1, $this->texts);

        $leo = Child::create(['lan' => '1002', 'first_name' => 'Leo', 'last_name' => 'Shah', 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01']);
        $priya = Person::create(['name' => 'Priya Shah']);
        ChildPerson::create(['child_id' => $leo->id, 'person_id' => $priya->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true]);

        $make = ['child_id' => $leo->id, 'person_id' => $priya->id];
        $a = $this->actingAs($this->admin)->postJson(route('parent-app.invitations.store'), $make)->assertOk()->json('invite.code');
        $b = $this->actingAs($this->admin)->postJson(route('parent-app.invitations.store'), $make)->assertOk()->json('invite.code');
        $this->assertSame($a, $b);
        $this->assertSame(1, ParentInvite::codes()->count());

        // A double click on "New code" makes one new code, not two.
        $invite = ParentInvite::codes()->sole();
        $c = $this->actingAs($this->admin)->postJson(route('parent-app.invitations.regenerate', $invite))->assertOk()->json('invite.code');
        $d = $this->actingAs($this->admin)->postJson(route('parent-app.invitations.regenerate', $invite))->assertOk()->json('invite.code');
        $this->assertSame($c, $d);
        $this->assertSame(1, ParentInvite::codes()->active()->count());
    }

    public function test_the_messages_page_sends_one_key_per_draft_and_disables_send_while_sending(): void
    {
        $html = $this->actingAs($this->admin)->get(route('messages.index'))->assertOk()->getContent();

        $this->assertStringContainsString('_idem: this.newKey', $html);
        $this->assertStringContainsString('_idem: this.replyKey', $html);
        $this->assertStringContainsString(":disabled=\"! canSend()\" @click=\"sendNew()\" x-text=\"busy ? 'Sending…' : sendLabel()\"", $html);
    }

    /* ---- QA round 7, B-06: the server side, key and words both ---- */

    public function test_the_same_payload_with_the_same_key_twice_stores_one_message(): void
    {
        $send = ['to' => 'everyone', 'body' => 'We are closed Monday for staff training', '_idem' => 'compose-1'];

        $this->actingAs($this->admin)->postJson(route('messages.store'), $send)->assertOk();
        $texts = $this->texts;
        $this->actingAs($this->admin)->postJson(route('messages.store'), $send)->assertOk()->assertHeader('X-Send-Once', 'replayed');

        $this->assertSame(1, Message::count());
        $this->assertSame($texts, $this->texts, 'nobody was texted twice');
    }

    public function test_different_keys_are_two_messages(): void
    {
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'everyone', 'body' => 'Picture day Friday.', '_idem' => 'compose-1'])->assertOk();
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'everyone', 'body' => 'Pajama day Thursday.', '_idem' => 'compose-2'])->assertOk();

        $this->assertSame(2, Message::count());

        // The same words with a new key are a new message too — once the half-minute has passed.
        $this->travel(31)->seconds();
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'everyone', 'body' => 'Picture day Friday.', '_idem' => 'compose-3'])->assertOk();
        $this->assertSame(3, Message::count());
    }

    public function test_the_same_words_to_the_same_families_within_half_a_minute_go_once_whatever_the_key(): void
    {
        // A page that made a fresh key per press: the words still decide.
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'everyone', 'body' => 'We are closed Monday for staff training', '_idem' => 'press-1'])->assertOk();
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'everyone', 'body' => 'We are closed Monday for staff training', '_idem' => 'press-2'])->assertOk()->assertHeader('X-Send-Once', 'replayed');
        $this->assertSame(1, Message::count());

        // To other families it is another message.
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'via' => 'text', 'child_id' => $this->ava->id, 'body' => 'We are closed Monday for staff training', '_idem' => 'press-3'])->assertOk();
        $this->assertSame(2, Message::count());

        // And a reply to the same thread, same words, new key: once.
        $thread = MessageThread::query()->orderByDesc('id')->first();
        $this->actingAs($this->admin)->postJson(route('messages.reply', $thread), ['body' => 'Back Tuesday', '_idem' => 'r-1'])->assertOk();
        $this->actingAs($this->admin)->postJson(route('messages.reply', $thread), ['body' => 'Back Tuesday', '_idem' => 'r-2'])->assertOk();
        $this->assertSame(2, $thread->messages()->count());
    }

    public function test_a_refused_send_frees_both_keys(): void
    {
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'everyone', '_idem' => 'k1'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'everyone', 'body' => 'Fixed it', '_idem' => 'k1'])->assertOk()->assertHeaderMissing('X-Send-Once');
        $this->assertSame(1, Message::count());
    }

    public function test_the_invite_pages_send_a_key_made_when_the_form_opens(): void
    {
        $this->actingAs($this->admin)->post(route('parent-app.invite', ['child' => $this->ava->lan]), ['_idem' => 'row-key'])->assertRedirect();
        $this->actingAs($this->admin)->post(route('parent-app.invite', ['child' => $this->ava->lan]), ['_idem' => 'row-key'])->assertRedirect();
        $this->assertSame(1, ParentInvite::where('kind', '!=', 'code')->count());

        $page = $this->actingAs($this->admin)->get(route('parent-app.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="_idem" value="[0-9a-f-]{36}" data-send-key/', $page, 'Invite all carries its key');
        $this->assertStringContainsString("this.sendKeys[sendKey] ??= window.sendKey(); body = { ...(body || {}), _idem: this.sendKeys[sendKey] };", $page);

        $record = $this->actingAs($this->admin)->get(route('children.show', $this->ava->lan))->assertOk()->getContent();
        $this->assertStringContainsString('body: JSON.stringify({ _idem: this.inviteKeys[url] })', $record);
    }
    public function test_every_send_route_is_guarded(): void
    {
        foreach (['messages.store', 'messages.reply', 'parent-app.invite', 'parent-app.invite-all', 'parent-app.invitations.store',
            'parent-app.invitations.bulk', 'parent-app.invitations.regenerate', 'children.people.invite-code', 'api.parent.send'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains('send-once', $route->gatherMiddleware(), $name);
        }
    }
}
