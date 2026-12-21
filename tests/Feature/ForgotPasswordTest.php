<?php

namespace Tests\Feature;

use App\Http\Controllers\ForgotPasswordController;
use App\Models\LoginEvent;
use App\Models\User;
use App\Services\Mail\MailConfigError;
use App\Services\Mail\Mailer;
use App\Services\Mail\MailSendError;
use App\Services\SignInThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Forgot password? on the sign-in page: an emailed link, the same answer for
 * every address, and nothing changes until the link is followed. Mail goes
 * to a fake — nothing leaves the machine.
 */
class ForgotPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const NEW = 'NewPassword1234';

    private User $teacher;

    private object $mailer;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('reset-ip:127.0.0.1');

        $this->teacher = User::factory()->create([
            'role' => 'teacher', 'name' => 'Bea Santos', 'email' => 'bea@example.com', 'password' => 'old-password-1', 'employment' => 'FT',
        ]);

        $this->mailer = new class implements Mailer
        {
            public array $sent = [];

            public ?\Throwable $fail = null;

            public function sendEmail(string $to, ?string $toName, string $subject, string $html, string $text, string $category, array $inline = [], array $cc = []): void
            {
                if ($this->fail) {
                    throw $this->fail;
                }
                $this->sent[] = compact('to', 'subject', 'html', 'text', 'category', 'inline');
            }
        };
        $this->app->instance(Mailer::class, $this->mailer);
    }

    public function test_the_sign_in_page_links_to_it(): void
    {
        $this->get(route('login'))->assertOk()
            ->assertSee('href="'.route('password.request').'"', false)
            ->assertDontSee('Passwords are reset by an administrator');

        $this->get(route('password.request'))->assertOk()->assertSee('Forgot your password?')
            ->assertSee('href="'.route('login').'"', false);
    }

    // ── Asking for a link ─────────────────────────────────────────────

    public function test_a_known_address_gets_one_email_and_the_old_password_still_works(): void
    {
        $this->post(route('password.email'), ['email' => 'bea@example.com'])
            ->assertSessionHas('status', ForgotPasswordController::sent());

        $this->assertCount(1, $this->mailer->sent);
        $sent = $this->mailer->sent[0];
        $this->assertSame('bea@example.com', $sent['to']);
        $this->assertSame('Reset your AngelNest password', $sent['subject']);
        $this->assertSame('password-reset', $sent['category']);
        foreach (['text', 'html'] as $part) {
            $this->assertStringContainsString('Hi Bea,', $sent[$part]);
            $this->assertStringContainsString('60 minutes', $sent[$part]);
            $this->assertStringContainsString('If you didn’t ask for this, you can ignore this email — your password hasn’t changed.', $sent[$part]);
        }
        $this->assertSame(1, substr_count($sent['html'], 'Choose a new password</a>'), 'one button');
        $this->assertStringNotContainsString('{{', $sent['text'].$sent['html']);
        $this->assertMatchesRegularExpression('#/reset-password/[A-Za-z0-9]{40,}\?email=bea%40example.com#', $sent['text']);

        // Asking changed nothing.
        $this->assertTrue(Hash::check('old-password-1', $this->teacher->fresh()->password));
    }

    public function test_an_unknown_address_gets_the_same_answer_and_no_email(): void
    {
        $known = $this->post(route('password.email'), ['email' => 'bea@example.com']);
        $unknown = $this->post(route('password.email'), ['email' => 'nobody@example.com']);

        $unknown->assertSessionHas('status', ForgotPasswordController::sent());
        $this->assertSame($known->status(), $unknown->status());
        $this->assertSame($known->headers->get('Location'), $unknown->headers->get('Location'));
        $this->assertCount(1, $this->mailer->sent);
    }

    public function test_the_answer_says_the_same_on_the_page(): void
    {
        $this->from(route('password.request'))->followingRedirects()
            ->post(route('password.email'), ['email' => 'nobody@example.com'])
            ->assertSee('If that address belongs to an AngelNest account, we’ve emailed it a link', false);
    }

    public function test_inactive_staff_get_the_same_answer_and_no_email(): void
    {
        $this->teacher->forceFill(['employment' => 'INACTIVE'])->save();

        $this->post(route('password.email'), ['email' => 'bea@example.com'])
            ->assertSessionHas('status', ForgotPasswordController::sent());

        $this->assertCount(0, $this->mailer->sent);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_the_link_is_built_on_app_url_not_the_host_that_asked(): void
    {
        config(['app.url' => 'https://angelnest.example']);

        $this->withServerVariables(['HTTP_HOST' => 'evil.test'])
            ->post('http://evil.test/forgot-password', ['email' => 'bea@example.com']);

        $text = $this->mailer->sent[0]['text'];
        $this->assertStringContainsString('https://angelnest.example/reset-password/', $text);
        $this->assertStringNotContainsString('evil.test', $text.$this->mailer->sent[0]['html']);
    }

    public function test_a_second_request_within_the_minute_does_not_send_again(): void
    {
        $this->post(route('password.email'), ['email' => 'bea@example.com']);
        $this->post(route('password.email'), ['email' => 'bea@example.com'])
            ->assertSessionHas('status', ForgotPasswordController::sent());

        $this->assertCount(1, $this->mailer->sent);
    }

    public function test_one_device_gets_about_five_asks_a_quarter_hour_and_the_same_answer_after(): void
    {
        foreach (range(1, 5) as $i) {
            $this->post(route('password.email'), ['email' => "nobody{$i}@example.com"])
                ->assertSessionHas('status', ForgotPasswordController::sent());
        }

        // The sixth: same words, no error, nothing sent — even for a real account.
        $this->post(route('password.email'), ['email' => 'bea@example.com'])
            ->assertSessionHas('status', ForgotPasswordController::sent())
            ->assertSessionHasNoErrors();
        $this->assertCount(0, $this->mailer->sent);
        $this->assertSame(1, LoginEvent::where('outcome', LoginEvent::BLOCKED)->where('method', 'reset_request')->count());

        // Fifteen minutes on, it works again.
        $this->travel(16)->minutes();
        $this->post(route('password.email'), ['email' => 'bea@example.com']);
        $this->assertCount(1, $this->mailer->sent);
    }

    public function test_every_ask_is_in_the_login_history_without_the_link(): void
    {
        $this->post(route('password.email'), ['email' => 'bea@example.com']);
        $this->post(route('password.email'), ['email' => 'nobody@example.com']);

        $asks = LoginEvent::where('outcome', LoginEvent::RESET_REQUESTED)->orderBy('id')->get();
        $this->assertSame(['bea@example.com', 'nobody@example.com'], $asks->pluck('email')->all());
        $this->assertSame($this->teacher->id, $asks[0]->user_id);
        $this->assertSame('127.0.0.1', $asks[0]->ip_address);
        $this->assertNotNull($asks[0]->created_at);
        $this->assertSame('Password reset requested', $asks[0]->label());

        $token = $this->tokenFromLastEmail();
        $this->assertStringNotContainsString($token, LoginEvent::all()->toJson());
    }

    public function test_a_refused_send_answers_the_same_and_withdraws_the_token(): void
    {
        $this->mailer->fail = new MailSendError(422, 'bad address');

        $this->post(route('password.email'), ['email' => 'bea@example.com'])
            ->assertSessionHas('status', ForgotPasswordController::sent());

        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_no_mail_settings_says_so_for_every_address(): void
    {
        $this->app->bind(Mailer::class, fn () => throw new MailConfigError('MAILTRAP_API_TOKEN is not set'));

        foreach (['bea@example.com', 'nobody@example.com'] as $email) {
            $this->post(route('password.email'), ['email' => $email])
                ->assertSessionHas('error', fn ($m) => str_contains($m, 'not set up'));
        }
    }

    // ── The page the link opens ───────────────────────────────────────

    public function test_the_page_shows_the_address_read_only_and_the_rules_up_front(): void
    {
        $token = $this->requestLink();

        $this->get(route('password.reset', ['token' => $token, 'email' => 'bea@example.com']))
            ->assertOk()
            ->assertSee('Set a new password')
            ->assertSee('value="bea@example.com" readonly', false)
            ->assertSee('At least 12 characters')
            ->assertSee('At least one letter and one number')
            ->assertSee('Typed the same in both boxes')
            ->assertSee('Different from your current password')
            ->assertSee("x-text=\"show ? 'Hide' : 'Show'\"", false);
    }

    public function test_a_valid_link_resets_the_password_and_signs_out_other_sessions(): void
    {
        // Another device, signed in with "remember me".
        $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'old-password-1', 'remember' => '1']);
        $this->assertAuthenticatedAs($this->teacher);
        $this->get(route('profile.edit'));
        $otherDevice = session()->all();
        $rememberBefore = $this->teacher->fresh()->remember_token;

        // This device: signed out, follows the link.
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->teacher->forceFill(['must_change_password' => true, 'temp_password_expires_at' => now()->addDay()])->save();
        $token = $this->requestLink();

        $this->post(route('password.store'), [
            'token' => $token, 'email' => 'bea@example.com',
            'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertRedirect(route('login'))->assertSessionHas('success', 'Password updated — sign in with your new password.');

        $fresh = $this->teacher->fresh();
        $this->assertTrue(Hash::check(self::NEW, $fresh->password));
        $this->assertFalse($fresh->mustChangePassword());
        $this->assertNull($fresh->temp_password_expires_at);
        $this->assertNotSame($rememberBefore, $fresh->remember_token, 'remember-me ends everywhere');

        $done = LoginEvent::where('outcome', LoginEvent::PASSWORD_RESET)->sole();
        $this->assertSame('Email link', $done->source());
        $this->assertSame('Password reset completed', $done->label());

        // The other device's session is over.
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withSession($otherDevice)->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();

        // Old password fails, new one works.
        $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'old-password-1'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => self::NEW]);
        $this->assertAuthenticatedAs($fresh);
    }

    public function test_a_reset_sends_the_changed_notice(): void
    {
        $this->resetWith($this->requestLink());

        $notice = end($this->mailer->sent);
        $this->assertSame('bea@example.com', $notice['to']);
        $this->assertSame('Your AngelNest password was changed', $notice['subject']);
        $this->assertStringContainsString('If this wasn’t you, contact the office.', $notice['html']);
        $this->assertStringContainsString("If this wasn't you, contact the office.", $notice['text']);
        $this->assertStringNotContainsString('{{', $notice['text'].$notice['html']);
        $this->assertStringNotContainsString(self::NEW, $notice['text'].$notice['html']);
    }

    public function test_a_reset_lifts_a_sign_in_lockout(): void
    {
        $throttle = SignInThrottle::for('login');
        $request = Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
        foreach (range(1, 5) as $i) {
            $throttle->hit($request, 'bea@example.com');
        }
        $this->assertNotNull($throttle->blockedFor($request, 'bea@example.com'));

        $this->resetWith($this->requestLink());

        $this->assertNull($throttle->blockedFor($request, 'bea@example.com'));
        $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => self::NEW]);
        $this->assertAuthenticated();
    }

    public function test_a_reset_leaves_the_kiosk_pin_alone(): void
    {
        $pin = str_repeat('7', (int) config('kiosk.pin_length'));
        $this->teacher->setKioskPin($pin);
        $before = $this->teacher->fresh()->only('kiosk_pin_index', 'kiosk_pin_hash', 'card_index', 'card_hash');

        $this->resetWith($this->requestLink());

        $this->assertSame($before, $this->teacher->fresh()->only('kiosk_pin_index', 'kiosk_pin_hash', 'card_index', 'card_hash'));
        $this->assertTrue(Hash::check($pin, $this->teacher->fresh()->kiosk_pin_hash));
    }

    // ── Links that no longer work ─────────────────────────────────────

    public function test_a_used_link_shows_the_friendly_page(): void
    {
        $token = $this->requestLink();
        $this->resetWith($token);

        $this->get(route('password.reset', ['token' => $token, 'email' => 'bea@example.com']))
            ->assertStatus(410)->assertSee('This link has expired or was already used')
            ->assertSee('href="'.route('password.request').'"', false);

        $this->resetWith($token, 'AnotherPass1234')->assertStatus(410)->assertSee('This link has expired or was already used');
        $this->assertTrue(Hash::check(self::NEW, $this->teacher->fresh()->password));
    }

    public function test_an_expired_link_is_refused_after_sixty_minutes(): void
    {
        $token = $this->requestLink();

        $this->travel(59)->minutes();
        $this->get(route('password.reset', ['token' => $token, 'email' => 'bea@example.com']))->assertOk();

        $this->travel(2)->minutes();
        $this->get(route('password.reset', ['token' => $token, 'email' => 'bea@example.com']))
            ->assertStatus(410)->assertSee('This link has expired or was already used');
        $this->resetWith($token)->assertStatus(410);

        $this->assertTrue(Hash::check('old-password-1', $this->teacher->fresh()->password));
    }

    public function test_the_lifetime_comes_from_config(): void
    {
        config(['auth.passwords.users.expire' => 30]);
        $token = $this->requestLink();
        $this->assertStringContainsString('30 minutes', end($this->mailer->sent)['text']);

        $this->travel(31)->minutes();
        $this->resetWith($token)->assertStatus(410);
    }

    public function test_a_link_for_another_address_or_a_forged_one_is_refused(): void
    {
        User::factory()->create(['role' => 'teacher', 'email' => 'amy@example.com', 'password' => 'amy-password-1']);
        $token = $this->requestLink();

        $this->get(route('password.reset', ['token' => $token, 'email' => 'amy@example.com']))->assertStatus(410);
        $this->resetWith($token, self::NEW, 'amy@example.com')->assertStatus(410);
        $this->resetWith(str_repeat('a', 64))->assertStatus(410);

        $this->assertTrue(Hash::check('amy-password-1', User::where('email', 'amy@example.com')->sole()->password));
        $this->assertTrue(Hash::check('old-password-1', $this->teacher->fresh()->password));
    }

    public function test_a_newer_link_switches_off_the_older_one(): void
    {
        $old = $this->requestLink();
        $this->travel(2)->minutes();
        $new = $this->requestLink();
        $this->assertNotSame($old, $new);

        $this->resetWith($old)->assertStatus(410);
        $this->resetWith($new)->assertRedirect(route('login'));
    }

    // ── The password rules ────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function badPasswords(): array
    {
        return [
            'under 12' => ['short1', 'short1', 'Use at least 12 characters.'],
            'no number' => ['abcdefghijklm', 'abcdefghijklm', 'Include at least one number.'],
            'mismatch' => [self::NEW, 'NewPassword9999', 'The two passwords don’t match. Type the same password in both boxes.'],
            'same as now' => ['old-password-1', 'old-password-1', 'Choose a password that’s different from your current one.'],
        ];
    }

    #[DataProvider('badPasswords')]
    public function test_a_bad_password_is_refused_with_its_own_message_and_the_email_kept(string $password, string $confirm, string $message): void
    {
        $token = $this->requestLink();
        $page = route('password.reset', ['token' => $token, 'email' => 'bea@example.com']);

        $this->from($page)->post(route('password.store'), [
            'token' => $token, 'email' => 'bea@example.com', 'password' => $password, 'password_confirmation' => $confirm,
        ])->assertRedirect($page)->assertSessionHasErrors(['password' => $message]);

        $this->get($page)->assertOk()->assertSee($message)->assertSee('value="bea@example.com"', false);
        $this->assertTrue(Hash::check('old-password-1', $this->teacher->fresh()->password));
    }

    // ── Every kind of login ───────────────────────────────────────────

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function logins(): array
    {
        return [
            'teacher' => [['role' => 'teacher', 'login_type' => null], 'dashboard'],
            'kitchen' => [['role' => 'teacher', 'login_type' => 'kitchen'], 'kitchen.index'],
            'chores' => [['role' => 'teacher', 'login_type' => 'chores'], 'chores.index'],
            'director' => [['role' => 'admin', 'login_type' => 'director', 'job_role' => 'Director'], 'dashboard'],
        ];
    }

    #[DataProvider('logins')]
    public function test_every_login_type_resets_the_same_way_and_lands_on_its_home(array $attributes, string $home): void
    {
        $this->teacher->forceFill($attributes)->save();

        $this->resetWith($this->requestLink())->assertRedirect(route('login'));

        $this->followingRedirects()->post(route('login.store'), ['email' => 'bea@example.com', 'password' => self::NEW])->assertOk();
        $this->assertAuthenticatedAs($this->teacher->fresh());

        // Their home: the dashboard for teachers and directors; a Kitchen or
        // Chores login is kept to its own page, so the dashboard is refused.
        $response = $this->get(route('dashboard'));
        $home === 'dashboard' ? $response->assertOk() : $response->assertForbidden();
        $this->get(route($home))->assertOk();
    }

    private function requestLink(): string
    {
        $this->post(route('password.email'), ['email' => 'bea@example.com']);

        return $this->tokenFromLastEmail();
    }

    private function tokenFromLastEmail(): string
    {
        preg_match('#/reset-password/([A-Za-z0-9]+)\?#', end($this->mailer->sent)['text'], $m);

        return $m[1];
    }

    private function resetWith(string $token, string $password = self::NEW, string $email = 'bea@example.com')
    {
        return $this->post(route('password.store'), [
            'token' => $token, 'email' => $email, 'password' => $password, 'password_confirmation' => $password,
        ]);
    }
}
