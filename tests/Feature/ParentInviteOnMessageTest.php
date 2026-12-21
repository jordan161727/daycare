<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Message;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Models\User;
use App\Services\ParentOnboarding;
use App\Services\ParentPortal;
use App\Services\Texter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Texts and the app invite (24 Nov 2026).
 *
 *  - Nobody in a family with Texts ticked: the message is refused, with a
 *    word on what to tick, and nothing is saved.
 *  - Texts ticked: the message goes, and says which parents it went to.
 *  - A parent's first message brings a second text: an invite to the app,
 *    a link good for 48 hours. Once only; never to a parent on the app.
 *  - The /invite page reads a link without using it.
 */
class ParentInviteOnMessageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Child $aariz;

    private Person $maria;

    private Person $omar;

    /** @var list<array{to: string, body: string, secret: bool}> */
    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-24 10:00', config('app.timezone')));

        $texts = &$this->texts;
        $this->app->instance(Texter::class, new class($texts) extends Texter
        {
            public function __construct(private array &$log) {}

            public function send(string $from, string $to, string $body, array $mediaUrls = []): bool
            {
                $this->log[] = ['to' => $to, 'body' => $body, 'secret' => false];

                return true;
            }

            public function sendSecret(string $from, string $to, string $body, string $logBody): bool
            {
                $this->log[] = ['to' => $to, 'body' => $body, 'secret' => true];

                return true;
            }
        });

        $this->admin = User::create(['name' => 'Ray Director', 'email' => 'ray@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->aariz = $this->child('Aariz', 'Alam', 'Toddler');
        $this->maria = $this->parent($this->aariz, 'Maria Alam', '(585) 555-0134', 'Mother', texts: true);
        $this->omar = $this->parent($this->aariz, 'Omar Alam', '585-555-0177', 'Father', texts: false);
    }

    /* --------------------------------------------- Texts not ticked: refused */

    public function test_a_family_with_nobody_ticked_is_refused_and_nothing_is_saved(): void
    {
        ChildPerson::where('person_id', $this->maria->id)->update(['gets_texts' => false]);

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'via' => 'text', 'child_id' => $this->aariz->id, 'body' => 'Hello'])
            ->assertStatus(422)
            ->assertJson(['message' => 'Nobody in Aariz’s family gets texts. Tick Texts for a parent on Aariz’s record (Family & pick-up), then send again.']);

        $this->assertSame(0, Message::count());
        $this->assertSame([], $this->texts);
        $this->assertSame(0, ParentInvite::count());
    }

    public function test_a_reply_in_a_family_with_nobody_ticked_is_refused(): void
    {
        $thread = $this->send()['thread_id'];
        ChildPerson::where('person_id', $this->maria->id)->update(['gets_texts' => false]);

        $this->actingAs($this->admin)->postJson(route('messages.reply', $thread), ['body' => 'Again'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Nobody in Aariz’s family gets texts.'));
        $this->assertSame(1, Message::count());
    }

    public function test_a_room_with_nobody_ticked_is_refused_but_one_family_ticked_goes(): void
    {
        ChildPerson::where('person_id', $this->maria->id)->update(['gets_texts' => false]);
        $other = $this->child('Bea', 'Cruz', 'Toddler');
        $this->parent($other, 'Lena Cruz', '(716) 555-0199', 'Mother', texts: false);

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'room', 'room' => 'Toddler', 'body' => 'Hello'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Nobody in Toddler gets texts. Tick Texts for the parents on the children’s records (Family & pick-up), then send again.');

        ChildPerson::where('person_id', $this->maria->id)->update(['gets_texts' => true]);
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'room', 'room' => 'Toddler', 'body' => 'Hello'])
            ->assertOk()
            ->assertJsonPath('summary', '1 families · 1 delivered · 1 skipped');
    }

    public function test_everyone_with_nobody_ticked_is_refused(): void
    {
        ChildPerson::where('person_id', $this->maria->id)->update(['gets_texts' => false]);

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'everyone', 'body' => 'Closed Friday'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Nobody gets texts yet. Tick Texts for the parents on the children’s records (Family & pick-up), then send again.');
    }

    /* ---------------------------------- Texts ticked: sent, with the names */

    public function test_the_message_says_which_parents_it_went_to(): void
    {
        $thread = $this->send()['thread_id'];

        $this->assertSame([['name' => 'Maria Alam', 'rel' => 'Mother']], Message::first()->sent_to);

        $msg = $this->actingAs($this->admin)->getJson(route('messages.show', $thread))->assertOk()->json('msgs.0');
        $this->assertSame('To Maria Alam (Mother)', $msg['to']);
        $this->assertStringEndsWith(' · To Maria Alam (Mother)', $msg['meta']);
        // Omar has Texts unticked: not texted, not named.
        $this->assertStringNotContainsString('Omar', $msg['to']);
    }

    /* ------------------------------------------- First message: the invite */

    public function test_the_first_message_brings_an_invite_text_after_it(): void
    {
        $this->send();

        $this->assertCount(2, $this->texts);
        $this->assertSame('Hello from the room', strtok($this->texts[0]['body'], "\n"));
        $this->assertFalse($this->texts[0]['secret']);

        $invite = $this->texts[1];
        $this->assertTrue($invite['secret']);
        $this->assertSame('+15855550134', $invite['to']);
        $this->assertMatchesRegularExpression(
            "~^You've been invited to follow Aariz at Little Angels Day Care Center\.\nOpen: \S+/invite/([A-Za-z0-9_-]{43}) \(expires in 48 hours\)$~",
            $invite['body'],
        );

        // Only the hash is kept.
        preg_match('~/invite/([A-Za-z0-9_-]{43})~', $invite['body'], $m);
        $row = ParentInvite::sole();
        $this->assertSame(hash('sha256', $m[1]), $row->token_hash);
        $this->assertStringNotContainsString($m[1], json_encode(ParentInvite::query()->get()->makeVisible('token_hash')->toArray()));
        $this->assertSame($this->aariz->id, $row->child_id);
        $this->assertSame('2026-11-26 10:00', $row->expires_at->timezone(config('app.timezone'))->format('Y-m-d H:i'));

        $this->assertSame(Person::APP_INVITED, $this->maria->fresh()->appState());
        // Omar was not texted, so not invited.
        $this->assertSame(Person::APP_NOT_INVITED, $this->omar->fresh()->appState());

        $this->assertDatabaseHas('activity_log', ['event' => 'invite_sent', 'subject_id' => $this->aariz->id]);
    }

    public function test_the_second_message_brings_no_second_invite(): void
    {
        $this->send();
        $this->send('And again');

        $this->assertSame(1, ParentInvite::count());
        $this->assertCount(3, $this->texts);
        $this->assertFalse($this->texts[2]['secret']);
    }

    public function test_a_parent_already_on_the_app_is_not_invited(): void
    {
        $this->maria->forceFill(['app_status' => Person::APP_ACTIVE, 'app_activated_at' => now()])->save();

        $this->send();

        $this->assertSame(0, ParentInvite::count());
        $this->assertCount(1, $this->texts);
    }

    public function test_a_sibling_sharing_a_parent_is_invited_for_once_in_a_room_message(): void
    {
        $sis = $this->child('Zara', 'Alam', 'Toddler');
        ChildPerson::create(['child_id' => $sis->id, 'person_id' => $this->maria->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true]);

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'room', 'room' => 'Toddler', 'body' => 'Hello'])->assertOk();

        $this->assertSame(1, ParentInvite::count());
    }

    public function test_the_log_never_carries_the_link(): void
    {
        $this->app->forgetInstance(Texter::class);
        $this->app->offsetUnset(Texter::class);
        config(['daycare.messages.driver' => 'log']);
        $logged = [];
        Log::listen(function ($e) use (&$logged) { $logged[] = $e->message; });

        $this->send();

        $line = collect($logged)->first(fn ($l) => str_contains($l, 'invited to follow'));
        $this->assertNotNull($line);
        $this->assertMatchesRegularExpression('~/invite/[A-Za-z0-9_-]{4}… \(expires~u', $line);
    }

    /* ------------------------------------------------------- The link page */

    public function test_the_invite_page_shows_each_state_and_reading_it_uses_nothing(): void
    {
        $token = $this->tokenFromFirstMessage();

        $this->get('/invite/'.$token)->assertOk()
            ->assertSee('You’re invited to follow Aariz', false)
            ->assertSee('added you as Aariz’s mother', false)
            ->assertSee('(•••) •••-0134', false)
            ->assertSee('This link expires Nov 26, 10:00 AM', false);
        $this->assertNull(ParentInvite::sole()->used_at);

        $this->travel(49)->hours();
        $this->get('/invite/'.$token)->assertOk()->assertSee('This link has expired');
        $this->assertSame(Person::APP_EXPIRED, $this->maria->fresh()->appState());

        $this->get('/invite/not-a-real-token')->assertNotFound()->assertSee('This link has expired');
    }

    public function test_signing_in_to_the_app_makes_the_parent_active_and_uses_the_link(): void
    {
        $token = $this->tokenFromFirstMessage();

        app(ParentPortal::class)->issueToken($this->maria->fresh(), 'iPhone');

        $this->assertSame(Person::APP_ACTIVE, $this->maria->fresh()->appState());
        $this->assertNotNull(ParentInvite::sole()->used_at);
        $this->get('/invite/'.$token)->assertOk()->assertSee('This invite was already used');
        $this->assertSame(ParentInvite::USED, app(ParentOnboarding::class)->validateInviteToken($token)['status']);
    }

    public function test_a_resend_cancels_the_old_link_and_the_fourth_in_a_day_is_refused(): void
    {
        $first = $this->tokenFromFirstMessage();
        $onboarding = app(ParentOnboarding::class);

        foreach (range(1, 3) as $i) {
            $onboarding->sendInvite($this->aariz, $this->maria->fresh(), $this->admin);
        }

        $this->assertSame(ParentInvite::CANCELLED, $onboarding->validateInviteToken($first)['status']);
        $this->assertSame(1, ParentInvite::open()->count());

        try {
            $onboarding->sendInvite($this->aariz, $this->maria->fresh(), $this->admin);
            $this->fail('A fourth resend went out.');
        } catch (\DomainException $e) {
            $this->assertSame('Limit reached — try again tomorrow.', $e->getMessage());
        }

        // Tomorrow, on the centre's clock, it goes again.
        $this->travelTo(Carbon::parse('2026-11-25 00:05', config('app.timezone')));
        $onboarding->sendInvite($this->aariz, $this->maria->fresh(), $this->admin);
        $this->assertSame(5, ParentInvite::count());
    }

    /* ---------------------------------------------------------------- helpers */

    private function send(string $body = 'Hello from the room'): array
    {
        return $this->actingAs($this->admin)
            ->postJson(route('messages.store'), ['to' => 'family', 'via' => 'text', 'child_id' => $this->aariz->id, 'body' => $body])
            ->assertOk()
            ->json();
    }

    private function tokenFromFirstMessage(): string
    {
        $this->send();
        preg_match('~/invite/([A-Za-z0-9_-]{43})~', collect($this->texts)->firstWhere('secret', true)['body'], $m);

        return $m[1];
    }

    private function child(string $first, string $last, string $room): Child
    {
        static $lan = 8100;

        return Child::create(['lan' => (string) ++$lan, 'first_name' => $first, 'last_name' => $last, 'status' => 'Active', 'classroom' => $room, 'classroom_override' => $room, 'dob' => '2024-03-01']);
    }

    private function parent(Child $child, string $name, string $cell, string $rel, bool $texts): Person
    {
        $person = Person::create(['name' => $name, 'cell' => $cell]);
        ChildPerson::create(['child_id' => $child->id, 'person_id' => $person->id, 'relationship' => $rel, 'is_guardian' => true, 'gets_texts' => $texts]);

        return $person;
    }
}
