<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds a Kitchen or Chores login to its own pages (Jordan, 11 Dec 2026).
 *
 * An allow-list, not a block-list: many of the app's signed-in pages are open
 * to any staff account (the register, the door, children's records), and a
 * page added next month must not quietly open to the cook. So a narrowed
 * login reaches the routes named below and nothing else that needs a sign-in;
 * the dashboard sends them to their own page, anything else is a 403.
 *
 * Pages that need no sign-in (the kiosks, the login screen) are left alone.
 */
class LimitLoginType
{
    /** Every login keeps these: their own account, clock, schedule and leave. */
    private const ALWAYS = [
        'password.change', 'password.change.update',
        'profile.edit', 'profile.update', 'profile.password.update', 'profile.photo.destroy', 'profile.name-format',
        'avatars.show',
        'clock.index', 'clock.punch',
        'staff-schedule.mine',
        'leave.index', 'leave.store', 'leave.destroy',
        'logout',
        // Their own page keeps itself current, like everybody's.
        'live-sync.version',
    ];

    /** And each type its own page. */
    private const PAGES = [
        'kitchen' => ['kitchen.index'],
        'chores' => ['chores.index', 'chores.toggle'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $route = $request->route();

        if (! $user || ! $user->isLimitedLogin() || ! $route
            || ! in_array('auth', $route->gatherMiddleware(), true)) {
            return $next($request);
        }

        $name = $route->getName();

        if (in_array($name, self::ALWAYS, true) || in_array($name, self::PAGES[$user->login_type] ?? [], true)) {
            return $next($request);
        }

        if ($name === 'dashboard') {
            return redirect()->route($user->homeRoute());
        }

        abort(403, 'Your '.$user->loginTypeLabel().' login cannot open this page.');
    }
}
