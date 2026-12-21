<?php

namespace App\Http\Controllers;

use App\Models\LoginEvent;
use App\Models\Setting;
use App\Models\User;
use App\Services\Mail\MailConfigError;
use App\Services\Mail\Mailer;
use App\Services\Mail\MailSendError;
use App\Services\Mail\PasswordChangedEmail;
use App\Services\Mail\PasswordResetEmail;
use App\Services\SignInThrottle;
use App\Support\NewPassword;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password as Passwords;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Forgot password? on the sign-in page.
 *
 * Emails a link, not a password. Anybody can type a staff address into the
 * form; a link changes nothing until the account holder follows it, where a
 * new password would also have switched off the one they have.
 *
 * The page answers the same whether or not the address has an account, the
 * account is inactive, or the device has asked too often — so it cannot be
 * used to find out who works here. Laravel's password broker keeps the tokens
 * (password_reset_tokens: hashed, auth.passwords.users.expire minutes, one
 * per account, a new one replacing the old); the sending is ours.
 */
class ForgotPasswordController extends Controller
{
    public const PASSWORD_UPDATED = 'Password updated — sign in with your new password.';

    /** The one answer to every request, whatever happened behind it. */
    public static function sent(): string
    {
        return 'If that address belongs to an AngelNest account, we’ve emailed it a link to choose a new password. It works for '.self::minutes().' minutes.';
    }

    public static function minutes(): int
    {
        return (int) config('auth.passwords.users.expire', 60);
    }

    /**
     * A link for an email, on APP_URL — never the Host header of the request
     * that asked, which anyone can set, and which would otherwise decide
     * where the emailed reset link points.
     */
    public static function appUrl(string $route, array $parameters = []): string
    {
        return rtrim((string) config('app.url'), '/').route($route, $parameters, false);
    }

    public function create()
    {
        return view('auth.forgot-password');
    }

    public function store(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $address = trim($data['email']);

        // About five asks per device per quarter hour. Past that the answer
        // is the same and nothing is sent: a different reply would let the
        // limit be used to probe addresses.
        $limit = config('auth.reset_throttle');
        $ipKey = 'reset-ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipKey, (int) $limit['ip_attempts'])) {
            SignInThrottle::for('reset')->record($request, $address);

            return back()->with('status', self::sent());
        }
        RateLimiter::hit($ipKey, (int) $limit['ip_decay_seconds']);

        $user = User::where('email', $address)->first();

        rescue(fn () => LoginEvent::create([
            'user_id' => $user?->id,
            'email' => mb_substr($address, 0, 255),
            'outcome' => LoginEvent::RESET_REQUESTED,
            'method' => 'reset_request',
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
        ]), null, false);

        // Before anything depends on the account, so a site with no mail set
        // up says so for every address alike.
        try {
            $mailer = app(Mailer::class);
        } catch (MailConfigError $e) {
            report($e);

            return back()->withInput()->with('error', 'Email is not set up on this site yet, so no link can be sent. Ask the director for a temporary password.');
        }

        /** @var PasswordBroker $broker */
        $broker = Passwords::broker();

        // Inactive staff and anything that is not a staff login get no email.
        // One email per address per minute (auth.passwords.users.throttle):
        // a second ask inside it is answered as if sent, and the first link
        // keeps working.
        if ($user?->canResetPassword() && ! $broker->getRepository()->recentlyCreatedToken($user)) {
            // Replaces any earlier token, so an older link stops working.
            $token = $broker->createToken($user);

            $email = PasswordResetEmail::render([
                'first_name' => $user->firstName(),
                'center_name' => self::centreName(),
                'reset_url' => self::appUrl('password.reset', ['token' => $token, 'email' => $user->email]),
                'expires_minutes' => (string) self::minutes(),
            ]);

            try {
                $mailer->sendEmail(
                    to: $user->email,
                    toName: $user->name,
                    subject: $email['subject'],
                    html: $email['html'],
                    text: $email['text'],
                    category: $email['category'],
                    inline: $email['inline'],
                );
            } catch (MailSendError $e) {
                // Logged, and the token withdrawn, but answered like any
                // other request: a different reply here would say the
                // address has an account.
                report($e);
                $broker->deleteToken($user);
            }
        }

        return back()->with('status', self::sent());
    }

    public function edit(Request $request, string $token)
    {
        $user = $this->holderOf((string) $request->query('email'), $token);

        if ($user === null) {
            return $this->linkExpired();
        }

        return view('auth.reset-password', ['token' => $token, 'email' => $user->email]);
    }

    public function update(Request $request)
    {
        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
        ]);

        // The link first: an old link with a short password is an old link.
        $user = $this->holderOf($request->input('email'), $request->input('token'));
        if ($user === null) {
            return $this->linkExpired();
        }

        $request->validate(['password' => NewPassword::rules($user)], NewPassword::messages());

        $status = Passwords::broker()->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) use ($request) {
                // Only the password. A kiosk PIN or badge is its own thing
                // and still works.
                $user->forceFill([
                    'password' => Hash::make($password),
                    'must_change_password' => false,
                    'temp_password_expires_at' => null,
                    'password_changed_at' => now(),
                    // Ends "remember me" on every device as well.
                    'remember_token' => Str::random(60),
                ])->save();

                $user->endSessions();

                rescue(fn () => LoginEvent::create([
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'outcome' => LoginEvent::PASSWORD_RESET,
                    'method' => 'link',
                    'ip_address' => $request->ip(),
                    'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
                ]), null, false);
            },
        );

        if ($status !== Passwords::PASSWORD_RESET) {
            return $this->linkExpired();
        }

        // Somebody locked out by too many wrong passwords (B-31) can now sign
        // in with the right one straight away.
        SignInThrottle::for('login')->clear($request, $user->email);

        $this->sendChangedNotice($user);

        return redirect()->route('login')->with('success', self::PASSWORD_UPDATED)->withInput(['email' => $user->email]);
    }

    /**
     * Whose link this is, if it still works: a real token for that address,
     * under its time, never used, and an account that may still reset.
     */
    private function holderOf(?string $email, ?string $token): ?User
    {
        if (blank($email) || blank($token)) {
            return null;
        }

        /** @var PasswordBroker $broker */
        $broker = Passwords::broker();
        $user = $broker->getUser(['email' => $email]);

        return $user instanceof User && $user->canResetPassword() && $broker->tokenExists($user, $token) ? $user : null;
    }

    private function linkExpired()
    {
        return response()->view('auth.reset-link-expired', [], 410);
    }

    private function sendChangedNotice(User $user): void
    {
        try {
            $email = PasswordChangedEmail::render([
                'first_name' => $user->firstName(),
                'center_name' => self::centreName(),
                'changed_at' => now()->format('M j, Y \a\t g:i A'),
                'signin_url' => self::appUrl('login'),
            ]);

            app(Mailer::class)->sendEmail(
                to: $user->email,
                toName: $user->name,
                subject: $email['subject'],
                html: $email['html'],
                text: $email['text'],
                category: $email['category'],
                inline: $email['inline'],
            );
        } catch (MailConfigError|MailSendError $e) {
            // The password is changed either way; a missing notice is logged,
            // not shown as a failure.
            report($e);
        }
    }

    private static function centreName(): string
    {
        return (string) Setting::get('company.name', config('daycare.company.name'));
    }
}
