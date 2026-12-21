<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        // A permission given to this person (App\Services\Permissions) opens
        // the route although their role would not, e.g. a teacher who may
        // approve leave. RequireWorkspace has already checked it is theirs.
        abort_unless($user && (in_array($user->role, $roles, true)
            || ($user instanceof \App\Models\User && \App\Services\Permissions::grantsRoute($user, $request))), 403);

        return $next($request);
    }
}
