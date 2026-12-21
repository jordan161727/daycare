<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Permissions;
use App\Services\StaffRoles;
use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every signed-in staff request is checked against the workspace picked at
 * sign-in (App\Services\StaffRoles; Dec 2026). It replaces LimitLoginType.
 *
 * Runs on the whole web group, so it covers every page, form post and AJAX
 * call without each route having to say so, and a route added next month is
 * closed to Chores and Kitchen until it is named here: an allow-list.
 *
 *  - No workspace yet: an account with one is put in it; with more than one
 *    a page goes to /choose-role and anything else is refused.
 *  - The workspace is read from the session and checked against the account
 *    each time, so a role taken away on the Staff page is gone at once and a
 *    role can never come from the browser.
 *  - Teacher and Director open what their account's role allows (the
 *    `role:` middleware on each route still decides admin pages).
 *  - Chores and Kitchen open their own pages and nothing else.
 *
 * The explicit `workspace:kitchen,director` alias (EnsureWorkspace) adds the
 * same check on a route group for anyone reading the routes file.
 */
class RequireWorkspace
{
    /** Every workspace keeps these: its own account, clock, schedule, leave and the picker. */
    public const ALWAYS = [
        'choose-role', 'choose-role.store', 'switch-role', 'switch-role.show',
        'password.change', 'password.change.update',
        'profile.edit', 'profile.update', 'profile.password.update', 'profile.photo.destroy', 'profile.name-format',
        'avatars.show',
        'clock.index', 'clock.punch',
        'staff-schedule.mine',
        'leave.index', 'leave.store', 'leave.destroy',
        'logout',
        'live-sync.version',
    ];

    /** What Chores and Kitchen open beyond that. A name ending in * covers its group. */
    public const PAGES = [
        'chores' => ['chores.index', 'chores.toggle', 'check-in.*', 'comments.index', 'messages.*', 'staff-schedule.*', 'notifications.*'],
        'kitchen' => ['kitchen.*', 'messages.*', 'notifications.*'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $route = $request->route();

        if (! $user instanceof User || ! $route || ! $this->signedInRoute($route->gatherMiddleware())) {
            return $next($request);
        }

        $name = (string) $route->getName();
        if (self::matches($name, self::ALWAYS)) {
            return self::workingAs($user, StaffRoles::active($user, $request), fn () => $next($request));
        }

        $role = StaffRoles::active($user, $request);

        if ($role === null) {
            $allowed = $user->allowedRoles();
            // Today's pick at the time clock, when there is one (Dec 2026).
            if (count($allowed) > 1 && ($picked = StaffRoles::pickedAtKioskToday($user)) !== null) {
                $allowed = [$picked];
            }
            if (count($allowed) === 1) {
                StaffRoles::start($user, $allowed[0], $request);
                $role = $allowed[0];
            } elseif ($request->isMethod('GET') && ! $request->expectsJson()) {
                return redirect()->guest(route('choose-role'));
            } else {
                abort(403, 'Choose today\'s role first.');
            }
        }

        if ($role === 'director') {
            return self::workingAs($user, $role, fn () => $next($request));
        }

        // Permissions (Dec 2026, App\Services\Permissions): a route that
        // belongs to a permission opens only to whoever has it — a teacher
        // whose Messages were removed is refused, and a Chores worker given
        // Kitchen gets in although Kitchen is not on the Chores menu.
        $permission = Permissions::isStaff($user) ? Permissions::forRoute($name) : null;
        if ($permission !== null) {
            if (Permissions::has($user, $permission, $role)) {
                return self::workingAs($user, $role, fn () => $next($request));
            }
            abort_if(Permissions::takenAway($user, $permission, $role), 403, 'You don\'t have permission for this ('.Permissions::label($permission).'). Ask the director.');
            // Never part of this role: refused below exactly as before.
        }

        if ($role === 'teacher' || self::allows($role, $name)) {
            return self::workingAs($user, $role, fn () => $next($request));
        }

        abort(403, 'Your '.StaffRoles::label($role).' role cannot open this page.');
    }

    /**
     * B-36 (Dec 2026): an admin who picked Teacher, Chores or Kitchen today
     * works as staff for the request — every `role`/isAdmin() check sees a
     * teacher (User::$workingAs). Only in memory, and cleared afterwards, so
     * nothing saved and nothing later in the process is affected.
     */
    private static function workingAs(User $user, ?string $role, Closure $next): Response
    {
        $user->workingAs = $user->isAdminAccount() && $role !== null && $role !== 'director' ? $role : null;

        try {
            return $next();
        } finally {
            $user->workingAs = null;
        }
    }

    /** Whether a Chores or Kitchen workspace may use this route. */
    public static function allows(string $role, string $name): bool
    {
        return self::matches($name, self::ALWAYS) || self::matches($name, self::PAGES[$role] ?? []);
    }

    private static function matches(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === $name || (str_ends_with($pattern, '*') && str_starts_with($name, substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    /** `auth`, or `auth:web`, `auth:anything` but the parent app's token guard. */
    private function signedInRoute(array $middleware): bool
    {
        foreach ($middleware as $m) {
            if (! is_string($m)) {
                continue;
            }
            if ($m === 'auth' || (str_starts_with($m, 'auth:') && ! str_contains($m, 'sanctum'))
                || $m === Authenticate::class) {
                return true;
            }
        }

        return false;
    }
}
