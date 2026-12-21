<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireWorkspace;
use App\Services\Permissions;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Permissions (Dec 2026) must not change who opens what until someone edits
 * them: each role's built-in defaults are exactly the routes that role
 * reached before. Read from the routes themselves, so a route added later is
 * covered too.
 */
class PermissionsParityTest extends TestCase
{
    /** What a workspace reached before permissions: role middleware + allow-list. */
    private function before(string $workspace, \Illuminate\Routing\Route $route): bool
    {
        $name = (string) $route->getName();
        $ok = true;
        foreach ($route->gatherMiddleware() as $m) {
            if (! is_string($m)) {
                continue;
            }
            if (str_starts_with($m, 'role:')) {
                $ok = $ok && in_array('teacher', explode(',', substr($m, 5)), true);
            }
            if (str_starts_with($m, 'workspace:')) {
                $ok = $ok && in_array($workspace, explode(',', substr($m, 10)), true);
            }
            if (str_starts_with($m, 'can:')) {
                $ok = false; // gates (DSS) are untouched by permissions
            }
        }
        if ($workspace !== 'teacher' && ! RequireWorkspace::allows($workspace, $name)) {
            $ok = false;
        }

        return $ok;
    }

    public function test_built_in_defaults_reproduce_todays_access_route_by_route(): void
    {
        $diffs = [];
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            $permission = Permissions::forRoute($name);
            if ($permission === null) {
                continue; // decided exactly as before
            }
            foreach (Permissions::ROLES as $workspace) {
                $was = $this->before($workspace, $route);
                $now = in_array($permission, Permissions::builtInDefaults($workspace), true);
                if ($was !== $now) {
                    $diffs[] = "$workspace $name: was ".($was ? 'open' : 'closed').", now ".($now ? 'open' : 'closed')." ($permission)";
                }
            }
        }

        $this->assertSame([], $diffs);
    }

    public function test_every_route_pattern_matches_a_real_route(): void
    {
        $names = collect(Route::getRoutes())->map->getName()->filter()->values();
        $dead = [];
        foreach (Permissions::CATALOGUE as $key => $entry) {
            foreach ($entry[3] as $pattern) {
                $hit = str_ends_with($pattern, '*')
                    ? $names->contains(fn ($n) => str_starts_with($n, substr($pattern, 0, -1)))
                    : $names->contains($pattern);
                if (! $hit && $pattern !== 'staff.permissions.*') {
                    $dead[] = "$key: $pattern";
                }
            }
        }

        $this->assertSame([], $dead);
    }

    public function test_owner_only_permissions_are_never_a_default(): void
    {
        foreach (Permissions::ROLES as $role) {
            foreach (Permissions::builtInDefaults($role) as $p) {
                $this->assertTrue(Permissions::grantable($p), "$role has owner-only $p");
            }
        }
    }
}
