<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\StaffRoles;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `workspace:kitchen,director` on a route group: only these workspaces, as
 * picked at sign-in and still allowed on the account. RequireWorkspace
 * already guards every route; this states it where the routes are read.
 */
class EnsureWorkspace
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $role = StaffRoles::active($user, $request);
        if ($role === null && count($user->allowedRoles()) === 1) {
            $role = $user->allowedRoles()[0];
        }

        abort_unless(($role !== null && in_array($role, $roles, true)) || \App\Services\Permissions::grantsRoute($user, $request), 403, 'Your '.StaffRoles::label($role).' role cannot do this.');

        return $next($request);
    }
}
