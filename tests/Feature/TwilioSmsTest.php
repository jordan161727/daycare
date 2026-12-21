<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Message;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as TwilioRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Texts through Twilio (24 Nov 2026) — with Twilio faked: every request the
 * app makes is caught here and nothing leaves the machine. What a parent
 * would receive, what happens when Twilio says no, and replies coming back.
 */
class TwilioSmsTest extends TestCase
{
    use RefreshDatabase;

    private const SID = 'AC_test_sid';

    private const TOKEN = 'test_auth_token';

    private User $admin;

    private Child $aariz;

    private Person $maria;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-24 10:00', config('app.timezone')));

        config([
            'daycare.messages.driver' => 'twilio',
            'services.twilio.sid' => self::SID,
            'services.twilio.token' => self::TOKEN,
            'daycare.messages.classroom_line' => '(716) 555-0143',
            'daycare.messages.office_line' => '(716) 555-0142',
            'daycare.parent_app.public_url' => 'https://jordan.littleangelsdc.fun',
        ]);
        Http::preventStrayRequests();
        Log::listen(function ($e) { $this->logged[] = $e->message; });

        $this->admin = User::create(['name' => 'Ray Director', 'email' => 'ray@example.com', 'password' => 'password', 'role' => 'admin']);
        $this->aariz = Child::create(['lan' => '8801', 'first_name' => 'Aariz', 'last_name' => 'Alam', 'status' => 'Active', 'classroom' => 'Toddler', 'classroom_override' => 'Toddler', 'dob' => '2024-03-01']);
        $this->maria = Person::create(['name' => 'Maria Alam', 'cell' => '(585) 555-0134']);
        ChildPerson::create(['child_id' => $this->aariz->id, 'person_id' => $this->maria->id, 'relationship' => 'Mother', 'is_guardian' => true, 'gets_texts' => true]);
    }

    public function test_a_message_and_the_first_invite_reach_twilio_as_a_parent_would_get_them(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1', 'status' => 'queued'], 201)]);

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'via' => 'text', 'child_id' => $this->aariz->id, 'body' => 'Aariz had a great day!'])
            ->assertOk()->assertJsonPath('summary', '1 delivered');

        $sent = Http::recorded()->map(fn ($pair) => $pair[0])->values();
        $this->assertCount(2, $sent, 'the message, then the invite');

        foreach ($sent as $request) {
            /** @var TwilioRequest $request */
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://api.twilio.com/2010-04-01/Accounts/'.self::SID.'/Messages.json', $request->url());
            $this->assertSame('Basic '.base64_encode(self::SID.':'.self::TOKEN), $request->header('Authorization')[0]);
            $this->assertSame('+15855550134', $request['To']);
        }

        // 1. The message: from the Classroom line, signed by the sender and room.
        $this->assertSame('+17165550143', $sent[0]['From']);
        $this->assertSame("Aariz had a great day!\n— Ray · Toddler", $sent[0]['Body']);

        // 2. The invite: from the Office line, with the whole link — it goes to the parent.
        $this->assertSame('+17165550142', $sent[1]['From']);
        $this->assertMatchesRegularExpression(
            "~^You've been invited to follow Aariz at Little Angels Day Care Center\.\nOpen: https://jordan\.littleangelsdc\.fun/invite/([A-Za-z0-9_-]{43}) \(expires in 48 hours\)$~",
            $sent[1]['Body'],
        );
        preg_match('~/invite/([A-Za-z0-9_-]{43})~', $sent[1]['Body'], $m);
        $this->assertSame(hash('sha256', $m[1]), ParentInvite::sole()->token_hash);

        // The link the parent got opens their page.
        $this->get('/invite/'.$m[1])->assertOk()->assertSee('You’re invited to follow Aariz', false);

        // And neither the token nor the auth token is in the log.
        $this->assertSame([], array_filter($this->logged, fn ($l) => str_contains($l, $m[1]) || str_contains($l, self::TOKEN)));
    }

    public function test_a_photo_goes_as_a_picture_message(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201)]);
        $this->maria->forceFill(['app_status' => Person::APP_INVITED])->save(); // no invite this time

        app(\App\Services\Messaging::class)->sendToFamily($this->aariz, 'room', 'Painting today', [['kind' => 'photo', 'path' => 'messages/media/p1.jpg']], $this->admin);

        $request = Http::recorded()[0][0];
        // Each photo as MediaUrl=…, the way Twilio reads it, never MediaUrl[0]=….
        $this->assertMatchesRegularExpression('/(^|&)MediaUrl=https?%3A%2F%2F[^&]*messages%2Fmedia/', $request->body());
        $this->assertStringNotContainsString('MediaUrl%5B', $request->body());
    }

    public function test_an_api_key_signs_in_and_the_messaging_service_carries_the_text(): void
    {
        config([
            'services.twilio.api_key' => 'SK_test_key',
            'services.twilio.api_secret' => 'test_key_secret',
            'services.twilio.messaging_service' => 'MG_test_service',
        ]);
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201)]);
        $this->maria->forceFill(['app_status' => Person::APP_INVITED])->save();

        app(\App\Services\Messaging::class)->sendToFamily($this->aariz, 'room', 'Hello', [], $this->admin);

        $request = Http::recorded()[0][0];
        // The account in the URL, the key in the sign-in.
        $this->assertSame('https://api.twilio.com/2010-04-01/Accounts/'.self::SID.'/Messages.json', $request->url());
        $this->assertSame('Basic '.base64_encode('SK_test_key:test_key_secret'), $request->header('Authorization')[0]);
        $this->assertSame('MG_test_service', $request['MessagingServiceSid']);
        $this->assertSame('+17165550143', $request['From']);
    }

    public function test_an_urgent_message_reaches_twilio_with_its_prefix(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201)]);
        $this->maria->forceFill(['app_status' => Person::APP_ACTIVE, 'app_activated_at' => now()])->save();
        ChildPerson::where('person_id', $this->maria->id)->update(['is_app_parent' => true]);

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'via' => 'app', 'urgent' => true, 'child_id' => $this->aariz->id, 'body' => 'Please call us.'])
            ->assertOk();

        $this->assertSame("URGENT: Please call us.\n— Ray · Toddler", Http::recorded()[0][0]['Body']);
    }

    public function test_with_one_number_for_both_lines_a_reply_follows_the_newest_conversation(): void
    {
        config(['daycare.messages.classroom_line' => '+17167064920', 'daycare.messages.office_line' => '+17167064920']);
        $url = route('sms.inbound');
        $reply = function (string $body) use ($url) {
            $params = ['From' => '+15855550134', 'To' => '+17167064920', 'Body' => $body];
            $this->withHeader('X-Twilio-Signature', $this->sign($url, $params))->post($url, $params)->assertOk();

            return Message::where('direction', Message::IN)->latest('id')->first()->thread->kind;
        };

        // Nothing yet: Office, where teachers can't see it.
        $this->assertSame('office', $reply('Hello?'));

        // The room wrote last: the reply goes to the Room conversation.
        $this->travel(1)->minutes();
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201)]);
        $this->maria->forceFill(['app_status' => Person::APP_INVITED])->save();
        app(\App\Services\Messaging::class)->sendToFamily($this->aariz, 'room', 'Aariz napped well', [], $this->admin);
        $this->travel(1)->minutes();
        $this->assertSame('room', $reply('Great, thanks'));
    }

    public function test_numbers_are_written_the_way_twilio_wants(): void
    {
        $this->assertSame('+17165550143', \App\Services\Texter::e164('(716) 555-0143'));
        $this->assertSame('+17165550143', \App\Services\Texter::e164('1 716 555 0143'));
        // A Philippine mobile, written locally or with its country code.
        $this->assertSame('+639284553960', \App\Services\Texter::e164('09284553960'));
        $this->assertSame('+639284553960', \App\Services\Texter::e164('+63 928 455 3960'));
        $this->assertNull(\App\Services\Texter::e164(''));
    }

    public function test_a_text_twilio_takes_is_logged_with_its_id_and_never_its_words(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123', 'status' => 'queued'], 201)]);

        app(\App\Services\Texter::class)->send('+17165550142', '+639284553960', 'URGENT: Please call us.');

        $line = collect($this->logged)->first(fn ($l) => str_starts_with($l, '[sms] Twilio took'));
        $this->assertSame('[sms] Twilio took a text +17165550142 → +639284553960 · SM123 · queued · URGENT · 23 chars', $line);
        $this->assertStringNotContainsString('Please call', implode("\n", $this->logged));
    }

    public function test_the_delivery_report_is_logged_and_needs_twilios_signature(): void
    {
        $url = route('sms.status');
        $params = ['MessageSid' => 'SM123', 'MessageStatus' => 'undelivered', 'ErrorCode' => '30034', 'To' => '+639284553960'];

        $this->withHeader('X-Twilio-Signature', 'bad')->post($url, $params)->assertForbidden();
        $this->withHeader('X-Twilio-Signature', $this->sign($url, $params))->post($url, $params)->assertNoContent();

        $this->assertContains('[sms] Twilio status SM123 → +639284553960: undelivered · error 30034', $this->logged);
    }

    public function test_a_reply_through_a_tunnel_is_checked_against_the_https_address_twilio_called(): void
    {
        // Twilio called https://abc123.ngrok-free.app/sms/inbound; the app sees plain http.
        $params = ['From' => '+15855550134', 'To' => '+17165550143', 'Body' => 'Via the tunnel'];
        $signed = $this->sign('https://abc123.ngrok-free.app/sms/inbound', $params);

        $this->withHeaders(['X-Twilio-Signature' => $signed, 'X-Forwarded-Host' => 'abc123.ngrok-free.app'])
            ->post('http://abc123.ngrok-free.app/sms/inbound', $params)->assertOk();
        $this->assertSame('Via the tunnel', Message::where('direction', Message::IN)->sole()->body);

        // Signed for another address, or with another token: still refused.
        $this->withHeaders(['X-Twilio-Signature' => $this->sign('https://evil.example/sms/inbound', $params), 'X-Forwarded-Host' => 'abc123.ngrok-free.app'])
            ->post('http://abc123.ngrok-free.app/sms/inbound', $params)->assertForbidden();
    }

    public function test_with_twilio_on_a_reply_is_refused_when_there_is_no_auth_token(): void
    {
        config(['services.twilio.token' => null]);

        $this->post(route('sms.inbound'), ['From' => '+15855550134', 'To' => '+17165550143', 'Body' => 'Hi'])->assertForbidden();
        $this->assertSame(0, Message::count());
        $this->assertNotEmpty(array_filter($this->logged, fn ($l) => str_contains($l, 'TWILIO_AUTH_TOKEN is not set')));
    }

    public function test_when_twilio_refuses_the_message_is_kept_and_counted_as_not_delivered(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['code' => 21211, 'message' => 'Invalid To number'], 400)]);

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'via' => 'text', 'child_id' => $this->aariz->id, 'body' => 'Hello'])
            ->assertOk()->assertJsonPath('summary', '0 delivered');

        $this->assertSame(0, Message::sole()->delivered);
        // The reason is in the log, without the text.
        $refused = array_values(array_filter($this->logged, fn ($l) => str_starts_with($l, '[sms] Twilio refused')));
        $this->assertSame('[sms] Twilio refused a text to +15855550134: HTTP 400 · code 21211 · Invalid To number', $refused[0]);
        $this->assertStringNotContainsString('Hello', implode(' ', $refused));
        // The invite row is kept (it can be resent); the log says it was not texted.
        $this->assertFalse(json_decode(\DB::table('activity_log')->where('event', 'invite_sent')->value('metadata'), true)['texted']);
    }

    public function test_without_twilio_keys_nothing_is_sent_and_the_log_says_why(): void
    {
        config(['services.twilio.sid' => null, 'services.twilio.token' => null]);
        Http::fake();

        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'via' => 'text', 'child_id' => $this->aariz->id, 'body' => 'Hello'])
            ->assertOk()->assertJsonPath('summary', '0 delivered');

        Http::assertNothingSent();
        $this->assertNotEmpty(array_filter($this->logged, fn ($l) => str_contains($l, 'TWILIO_ACCOUNT_SID and an API key')));
    }

    public function test_a_reply_and_stop_come_back_through_the_signed_webhook(): void
    {
        $url = route('sms.inbound');
        $post = fn (array $params, ?string $signature = null) => $this->withHeader('X-Twilio-Signature', $signature ?? $this->sign($url, $params))->post($url, $params);

        // Unsigned (or signed with the wrong key) is refused.
        $post(['From' => '+15855550134', 'To' => '+17165550143', 'Body' => 'Hi'], 'not-a-signature')->assertForbidden();

        // A reply lands in Aariz's room conversation.
        $post(['From' => '+15855550134', 'To' => '+17165550143', 'Body' => 'Thank you!'])->assertOk();
        $reply = Message::where('direction', Message::IN)->sole();
        $this->assertSame('Thank you!', $reply->body);
        $this->assertSame($this->maria->id, $reply->person_id);

        // STOP: no more texts to Maria.
        $post(['From' => '+15855550134', 'To' => '+17165550143', 'Body' => 'STOP'])->assertOk();
        $this->assertNotNull($this->maria->fresh()->texts_stopped_at);
        Http::fake();
        $this->actingAs($this->admin)->postJson(route('messages.store'), ['to' => 'family', 'via' => 'text', 'child_id' => $this->aariz->id, 'body' => 'Hello'])
            ->assertStatus(422);
        Http::assertNothingSent();

        // START: back on.
        $post(['From' => '+15855550134', 'To' => '+17165550143', 'Body' => 'START'])->assertOk();
        $this->assertNull($this->maria->fresh()->texts_stopped_at);
    }

    /** Twilio's signature: HMAC-SHA1 of the URL and the sorted params, with the auth token. */
    private function sign(string $url, array $params): string
    {
        ksort($params);
        $data = $url;
        foreach ($params as $k => $v) {
            $data .= $k.$v;
        }

        return base64_encode(hash_hmac('sha1', $data, self::TOKEN, true));
    }
}
