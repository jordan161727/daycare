<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Built on first use, so a missing token fails the email that needed
        // it (with MailConfigError) rather than every page of the site.
        // MAIL_SENDER=smtp sends through the MAIL_* account instead of Mailtrap.
        $this->app->bind(
            \App\Services\Mail\Mailer::class,
            fn () => config('services.mail_sender') === 'smtp'
                ? new \App\Services\Mail\SmtpMailer
                : new \App\Services\Mail\MailtrapMailer(config('services.mailtrap')),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The parent app's sign-in: a texted code costs money and is a door,
        // so a few tries a minute from one place and a few an hour for one
        // number. After sign-in, a generous limit per parent that still stops
        // a stuck poll from hammering the server.
        RateLimiter::for('parent-login-start', fn (Request $request) => [
            Limit::perMinute(5)->by('start-ip:'.$request->ip()),
            Limit::perHour(10)->by('start-phone:'.substr(\App\Models\Person::digits((string) $request->input('phone')), -10)),
        ]);
        // Checking a code: each code already dies after five wrong tries.
        RateLimiter::for('parent-login-verify', fn (Request $request) => Limit::perMinute(20)->by('verify-ip:'.$request->ip()));
        // A password has no five-tries limit of its own: hold each address and each parent —
        // by who the login names, so writing the number another way is no fresh allowance.
        RateLimiter::for('parent-login-password', fn (Request $request) => [
            Limit::perMinute(10)->by('password-ip:'.$request->ip()),
            Limit::perHour(20)->by('password-login:'.app(\App\Services\ParentPortal::class)->loginThrottleKey((string) $request->input('login'))),
        ]);
        // Typing an invite code at /join (25 Nov 2026): five tries a minute an
        // address, answered on the form rather than with a bare 429 page.
        RateLimiter::for('join', fn (Request $request) => Limit::perMinute(5)->by('join-ip:'.$request->ip())
            ->response(fn () => redirect()->back()->withInput($request->only('code'))->with('join_error', 'throttled')));
        RateLimiter::for('join-complete', fn (Request $request) => Limit::perMinute(10)->by('join-done-ip:'.$request->ip())
            ->response(fn () => redirect()->back()->withErrors(['password' => 'Too many tries — wait a minute and try again.'])));
        // The same, from the app (26 Nov 2026): a plain 429, which the app words itself.
        RateLimiter::for('parent-join', fn (Request $request) => Limit::perMinute(5)->by('join-ip:'.$request->ip()));
        RateLimiter::for('parent-join-complete', fn (Request $request) => Limit::perMinute(10)->by('join-done-ip:'.$request->ip()));
        RateLimiter::for('parent-api',fn (Request $request) => Limit::perMinute(120)->by('parent:'.($request->user()?->id ?? $request->ip())));

        // Who sees the DSS page (Phase 8.1, "Only you"): the users named in
        // DAYCARE_DSS_USERS, or any director when nobody is named — the
        // owner (User::isOwner: the director, or an untitled admin account),
        // not every admin: an office admin is not who "only you" meant.
        \Illuminate\Support\Facades\Gate::define('see-dss', function (\App\Models\User $user) {
            $allowed = array_filter(array_map('trim', explode(',', (string) config('daycare.dss.users', ''))));

            return $allowed === [] ? $user->isOwner() : in_array($user->email, $allowed, true);
        });

        // Pay rates and direct deposit: a permission (users.can_view_pay), not
        // a named person. Granting it is the owner's (User::canGrantPay).
        \Illuminate\Support\Facades\Gate::define('view-pay', fn (\App\Models\User $user) => $user->canSeePay());
        \Illuminate\Support\Facades\Gate::define('grant-pay', fn (\App\Models\User $user) => $user->canGrantPay());

        // One password rule for every form that sets one (QA, 16 Nov 2026):
        // at least twelve characters, letters and numbers. Not
        // uncompromised(): that asks a web service on every save, tests
        // included.
        \Illuminate\Validation\Rules\Password::defaults(
            fn () => \Illuminate\Validation\Rules\Password::min(12)->letters()->numbers()
        );

/*
         * Every sign-in, sign-out and failed attempt, written down.
         *
         * Hung off the framework's own events rather than off the login
         * controller, so a second way in cannot skip the log. See
         * RecordLoginEvent for why each write is guarded.
         *
         * Not registered here: Laravel finds RecordLoginEvent's handle*
         * methods on its own, and listing them again wrote every sign-in
         * twice (seen in the activity log, 28 Oct 2026).
         */

        /*
         * The centre's name, on every screen that prints or displays it.
         *
         * A composer rather than View::share, so the settings table is only
         * read when a view is actually rendered — a console command and an
         * API response have no name to print and should not pay for one.
         */
        View::composer('*', function ($view) {
            $view->with('companyName', Setting::get('company.name', config('daycare.company.name')));
            // The app's own name (QA, 15 Dec 2026: it was Daycare Attendance on
            // sign-in, Daycare Management on the password pages and the
            // dashboard, AngelNest in the menu). One value, PARENT_APP_NAME —
            // the name families already know from the parent app — in every
            // <title> and every place the app names itself.
            $view->with('appName', config('daycare.parent_app.name', 'AngelNest'));
        });
        // The bell in the top bar (Dec 2026): parents' messages, the
        // calendar and children's birthdays (App\Services\StaffNotices).
        View::composer('layouts.navbar', function ($view) {
            $view->with('bell', \App\Http\Controllers\NotificationController::forBell(auth()->user()));
        });
        // Every parent's message rings it, by text or from the app. A notice
        // that fails never stops the message itself from being saved.
        \App\Models\Message::created(function (\App\Models\Message $message) {
            rescue(fn () => app(\App\Services\StaffNotices::class)->parentMessage($message), null, true);
        });
        /*
         * The signed-out screens — the door kiosk and the staff time clock —
         * are the only routes in this app that answer without a login, so they
         * are rate limited. What they are protected against is somebody walking
         * a keyspace, and only the two endpoints that check a secret can be
         * walked. Those get a tight budget; everything else on those screens
         * gets a loose one.
         *
         * They used to share a single thirty-a-minute bucket keyed on the IP,
         * and that bucket counted page loads and button presses too. Every
         * tablet in a centre leaves by one address, so at shift change a dozen
         * staff punching in — a page load, an identify and a punch each — spent
         * the budget in under a minute and the screens started answering 429 to
         * everyone, families included. The clock worked in the morning and not
         * at eight fifty, which reads as a flaky device rather than a limit.
         *
         * Keyed on the address rather than the session: a script would simply
         * not send the cookie back.
         */

        // Where a secret is checked, and so where guessing happens: a PIN at
        // the door, a PIN or a card at the clock. The path is in the key so the
        // two screens cannot exhaust each other — a busy door must not be able
        // to stop staff clocking in. Thirty a minute is generous for a parent
        // with three children and nowhere near enough to walk a keyspace.
        RateLimiter::for('kiosk-secret', fn (Request $request) => Limit::perMinute(30)
            ->by($request->ip().'|'.$request->path()));

        // Loading the screen, and pressing a button the screen already offered.
        // Neither can be guessed at: a punch carries a ticket that only a card
        // or a PIN just accepted at this device can have produced, and a lock
        // ends a session that was already open. Still capped, so a loop cannot
        // sit on the endpoint, but capped well above what a room full of
        // tablets does at shift change.
        RateLimiter::for('kiosk', fn (Request $request) => Limit::perMinute(240)->by($request->ip()));

        // The room tablet's gear (QA K4, 16 Nov 2026): the administrator's
        // PIN, then the room code. Five tries per ten minutes for each, per
        // address and tablet — the tablet by its pairing cookie, so one
        // fumbling director at one tablet does not lock the gear on every
        // tablet in the building. A browser that sends no cookie shares the
        // address's one empty-cookie bucket, and the address as a whole gets
        // a looser cap on top, so throwing cookies away buys a few more
        // tries, not a keyspace. Answered with a status the tablet words as
        // "Too many tries — wait 10 minutes" rather than a bare 429 page.
        RateLimiter::for('room-setup', function (Request $request) {
            $minutes = (int) config('kiosk.setup_decay_minutes');
            $tries = (int) config('kiosk.setup_max_attempts');
            $tablet = sha1((string) $request->cookie(\App\Models\StaffDevice::cookieFor(\App\Models\StaffDevice::KIND_ROOM)));
            $tooMany = fn () => response()->json(['status' => 'too_many', 'minutes' => $minutes], 429);

            return [
                Limit::perMinutes($minutes, $tries)->by($request->ip().'|'.$tablet.'|'.$request->path())->response($tooMany),
                Limit::perMinutes($minutes, $tries * 4)->by($request->ip().'|'.$request->path())->response($tooMany),
            ];
        });
    }
}
