<?php

namespace Tests\Feature;

use App\Models\LoginEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * QA round 6, B-31: the sign-in form had no lockout — eleven wrong
 * passwords in a row for one address, from one IP, all simply answered.
 * Now five failures for an address from an IP hold it there for the
 * window, a looser limit holds an IP working through many addresses, a
 * successful sign-in starts the address again, and every refusal is in
 * Login history. Forgot password has the same limits on its own counters.
 */
class SignInThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const WRONG = 'The provided credentials do not match our records.';

    private User $bea;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-17 10:00:00'));
        config()->set('auth.throttle', ['attempts' => 5, 'decay_seconds' => 300, 'ip_attempts' => 20, 'ip_decay_seconds' => 900]);
        $this->bea = User::factory()->create(['role' => 'admin', 'email' => 'bea@example.com', 'password' => 'right-password-1', 'must_change_password' => false]);
    }

    public function test_the_sixth_attempt_is_refused_even_with_the_right_password(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'wrong-'.$i])
                ->assertSessionHasErrors(['email' => self::WRONG]);
        }

        $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'right-password-1'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertMatchesRegularExpression('/^Too many sign-in attempts\. Try again in \d+ seconds\.$/', session('errors')->first('email'));

        // In Login history: five failures, then the block.
        $this->assertSame(5, LoginEvent::where('outcome', LoginEvent::FAILED)->count());
        $blocked = LoginEvent::where('outcome', LoginEvent::BLOCKED)->sole();
        $this->assertSame('bea@example.com', $blocked->email);
        $this->assertSame('Blocked: too many tries', $blocked->label());
        $this->assertTrue($blocked->failed());
        $this->assertSame(6, LoginEvent::failures()->count());

        // Once the window has passed, the right password works.
        $this->travel(301)->seconds();
        $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'right-password-1'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->bea);
    }

    public function test_a_successful_sign_in_resets_the_counter(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'wrong-'.$i]);
        }
        $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'right-password-1'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->bea);
        $this->post(route('logout'));

        // Four more wrong ones are four, not eight: the fifth still gets checked.
        for ($i = 1; $i <= 4; $i++) {
            $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'again-'.$i])
                ->assertSessionHasErrors(['email' => self::WRONG]);
        }
        $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'right-password-1'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->bea);
    }

    public function test_known_and_unknown_addresses_are_answered_alike(): void
    {
        $answers = [];
        foreach (['bea@example.com', 'qa.nobody@angelnest.test'] as $email) {
            $seen = [];
            for ($i = 1; $i <= 6; $i++) {
                $response = $this->from(route('login'))->post(route('login.store'), ['email' => $email, 'password' => 'wrong-'.$i]);
                $seen[] = [$response->status(), $response->headers->get('Location'), preg_replace('/\d+ seconds/', 'N seconds', session('errors')->first('email'))];
            }
            $answers[$email] = $seen;
        }

        $this->assertSame($answers['bea@example.com'], $answers['qa.nobody@angelnest.test']);
        $this->assertSame(self::WRONG, $answers['bea@example.com'][0][2]);
        $this->assertSame('Too many sign-in attempts. Try again in N seconds.', $answers['bea@example.com'][5][2]);
    }

    public function test_one_ip_cannot_work_through_many_addresses(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->post(route('login.store'), ['email' => 'person'.$i.'@example.com', 'password' => 'guess'])
                ->assertSessionHasErrors(['email' => self::WRONG]);
        }

        // A fresh address, never tried, from the same IP: held.
        $this->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'right-password-1'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertStringStartsWith('Too many sign-in attempts.', session('errors')->first('email'));

        // Another IP is not.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->post(route('login.store'), ['email' => 'bea@example.com', 'password' => 'right-password-1'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->bea);
    }

    /**
     * Forgot password? has its own limit (about five asks per device per
     * quarter hour, forgot-password round) and, past it, the same neutral
     * answer as any other ask — no error that would mark the address.
     */
    public function test_forgot_password_has_its_own_quiet_limit(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->post(route('password.email'), ['email' => 'qa.nobody@angelnest.test'])->assertSessionHasNoErrors();
        }

        $this->post(route('password.email'), ['email' => 'qa.nobody@angelnest.test'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', \App\Http\Controllers\ForgotPasswordController::sent());

        $row = LoginEvent::where('outcome', LoginEvent::BLOCKED)->sole();
        $this->assertSame('Forgot password', $row->source());

        // Its own counter: the sign-in form is untouched.
        $this->post(route('login.store'), ['email' => 'qa.nobody@angelnest.test', 'password' => 'x'])->assertSessionHasErrors(['email' => self::WRONG]);
    }
}
