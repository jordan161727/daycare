<?php

namespace Tests\Feature\QA;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * QA sign-in scenarios L-07 / L-08: "Keep me signed in on this device".
 *
 * A new browser is simulated by dropping the session and the guard's cached
 * user, then sending back (or not) the remember cookie the sign-in set.
 */
class SignInQaTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeOutbound();

        $this->travelTo(Carbon::parse('2026-12-17 10:00:00', config('app.timezone')));

        // A director: signing in does not clock them in, so the sign-in lands
        // on the dashboard rather than the time clock.
        $this->director = User::factory()->create([
            'role' => 'admin',
            'email' => 'qa-director@example.com',
            'password' => 'right-password-1',
            'must_change_password' => false,
        ]);
    }

    public function test_L07_keep_me_signed_in_sets_a_long_lived_remember_cookie_that_signs_a_new_browser_in(): void
    {
        // The checkbox on the login form is name="remember".
        $this->get(route('login'))->assertOk()->assertSee('name="remember"', false);

        $response = $this->post(route('login.store'), [
            'email' => 'qa-director@example.com',
            'password' => 'right-password-1',
            'remember' => 'on',
        ]);
        $response->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->director);

        $cookie = $this->rememberCookie($response);
        $this->assertNotNull($cookie, 'Signing in with "Keep me signed in" ticked sets a remember_web_* cookie.');
        $this->assertTrue($cookie->isHttpOnly());
        // Laravel's remember cookie lasts about five years; anything beyond a
        // month is "long-lived" for this scenario.
        $this->assertGreaterThan(now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime());

        // A new browser: no session, no cached user, only the cookie.
        $this->dropSession();
        $this->assertGuest();

        // The response cookie value is already encrypted (EncryptCookies), so it
        // goes back exactly as sent, unencrypted by the test client.
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->get(route('dashboard'))
            ->assertOk();
        $this->assertAuthenticatedAs($this->director);
    }

    public function test_L08_without_keep_me_signed_in_there_is_no_remember_cookie_and_a_new_browser_must_sign_in(): void
    {
        $response = $this->post(route('login.store'), [
            'email' => 'qa-director@example.com',
            'password' => 'right-password-1',
        ]);
        $response->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->director);

        $this->assertNull($this->rememberCookie($response), 'No remember_web_* cookie without the box ticked.');

        $this->dropSession();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // ----------------------------------------------------------------- helpers

    /** The remember_web_<sha1> cookie a response set, if any. */
    private function rememberCookie(TestResponse $response): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if (str_starts_with($cookie->getName(), 'remember_web_') && $cookie->getValue() !== null && $cookie->getValue() !== '') {
                return $cookie;
            }
        }

        return null;
    }

    /** A closed browser: the session is gone and the guard forgets its user. */
    private function dropSession(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
    }
}
