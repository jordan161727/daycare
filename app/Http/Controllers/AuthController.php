<?php

namespace App\Http\Controllers;

use App\Models\TimePunch;
use App\Models\User;
use App\Services\SignInThrottle;
use App\Services\TimeClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function __construct(private TimeClock $clock) {}

    public function create()
    {
        return view('auth.login');
    }

    public function store(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Too many tries for this address from here, or from here at all:
        // not checked, a right password included (B-31). Counted by the
        // address as typed, so a known and an unknown one are answered alike.
        $throttle = SignInThrottle::for('login');
        if ($wait = $throttle->blockedFor($request, $credentials['email'])) {
            $throttle->record($request, $credentials['email']);

            return back()->withErrors(['email' => SignInThrottle::message($wait)])->onlyInput('email');
        }

        // A right password that is an expired temporary one is refused here,
        // inside the attempt, so it is logged as a failed sign-in rather than
        // a sign-in followed by a sign-out.
        $expired = false;
        // Inactive staff (QA, 22 Dec 2026): the right password is refused too,
        // and says why, so nobody keeps retrying it.
        $inactive = false;

        $signedIn = Auth::attemptWhen($credentials, function (User $user) use (&$expired, &$inactive) {
            if ($inactive = $user->isInactiveStaff()) {
                return false;
            }

            return ! ($expired = $user->temporaryPasswordExpired());
        }, $request->boolean('remember'));

        if ($inactive) {
            return back()->withErrors(['email' => \App\Http\Middleware\SignOutInactiveStaff::MESSAGE])->onlyInput('email');
        }

        if ($expired || ! $signedIn) {
            $throttle->hit($request, $credentials['email']);
        }

        if ($expired) {
            return back()->withErrors(['email' => 'That temporary password has expired. Ask the director for a new one.'])->onlyInput('email');
        }

        if (! $signedIn) {
            return back()->withErrors(['email' => 'The provided credentials do not match our records.'])->onlyInput('email');
        }

        $throttle->clear($request, $credentials['email']);
        $request->session()->regenerate();

        $arrival = $this->clockIn($request->user(), $request->ip());

        // Today's role (Dec 2026, App\Services\StaffRoles): one allowed role is
        // started straight away; more than one goes to the picker first.
        $roles = $request->user()->allowedRoles();
        // Picked Kitchen or Chores at the time clock this morning: that is
        // today's role, so no picker (Dec 2026). Switch role still works.
        if (count($roles) > 1 && ($picked = \App\Services\StaffRoles::pickedAtKioskToday($request->user())) !== null) {
            $roles = [$picked];
        }
        if (count($roles) > 1) {
            $request->session()->forget('url.intended');

            return redirect()->route('choose-role')->with('success', $arrival);
        }
        \App\Services\StaffRoles::start($request->user(), $roles[0], $request);
        $home = route(\App\Services\StaffRoles::home($roles[0]));
        // Chores and Kitchen open a handful of pages: a link saved from
        // anywhere else would only be refused, so they land on their own.
        if (in_array($roles[0], ['chores', 'kitchen'], true)) {
            $request->session()->forget('url.intended');
        }

        if ($arrival === null) {
            return redirect()->intended($home);
        }

        // Straight to the clock, not the dashboard: they have just been clocked
        // in without pressing anything, so the screen that says so — and holds
        // the lunch, break and clock-out buttons — is the one to land on.
        return redirect()->intended(route('clock.index'))->with('success', $arrival);
    }

    public function destroy(Request $request)
    {
        // Today's role ends with the session (role_logs).
        if ($request->user() instanceof User) {
            \App\Services\StaffRoles::end($request->user(), $request);
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // The sign-in page wipes Add child drafts left on this device, so the
        // next person on a shared iPad never sees one (QA, 16 Dec 2026).
        return redirect()->route('login')->with('signed_out', true);
    }

    /**
     * Signing in for the day is clocking in.
     *
     * Teachers reach for a login, not a clock — asking them to press both is
     * how a shift ends up with no start time on it. So the first sign-in of
     * the day writes the IN punch at the moment they signed in, and the clock
     * screen takes over from there for lunch, breaks and going home.
     *
     * Only the *first* sign-in, and only when nothing has been punched yet
     * today: somebody who clocked out at one and logs back in that evening to
     * look at next week's roster is not starting a second shift.
     *
     * @return ?string What to tell them, if anything was recorded.
     */
    private function clockIn(User $user, ?string $ip): ?string
    {
        if (! config('daycare.timesheet.clock.enabled') || $user->role !== 'teacher') {
            return null;
        }

        $today = today()->toDateString();

        if ($this->clock->punches($user->id, $today)->isNotEmpty()) {
            return null;
        }

        // A clock that cannot write must never be a locked door. The sign-in
        // stands, the punch is raised for somebody to look at, and the teacher
        // can still press Clock in themselves.
        try {
            $punch = $this->clock->punch(
                user: $user,
                type: TimePunch::IN,
                at: now(),
                ip: $ip,
            );
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return 'Clocked in at '.$punch->time().'. Use the time clock for lunch, breaks and going home.';
    }
}
