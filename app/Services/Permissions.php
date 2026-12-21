<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permissions (Dec 2026): what each person may do, finer than their role.
 *
 *  - Every permission covers a set of routes (by name). A route no
 *    permission names is decided as before: by its `role:` middleware and
 *    the workspace allow-list in RequireWorkspace.
 *  - A role (Teacher, Chores, Kitchen) starts with a default set. The
 *    built-in defaults below are exactly the access each role had before
 *    permissions existed; the owner may change them in Settings › Roles &
 *    permissions (role_permissions).
 *  - One person may then have a permission allowed on top of their role, or
 *    one of the role's removed (user_permissions).
 *  - The Director workspace has everything, always: permissions never take
 *    anything from the office. "Owner only" permissions are never handed to
 *    anyone else, so a teacher can never be given the keys to the building
 *    (passwords, roles, pay, Settings).
 *
 * Checked by RequireWorkspace on every signed-in request; EnsureUserHasRole
 * and EnsureWorkspace let a granted permission through a `role:admin` or
 * `workspace:` route.
 */
class Permissions
{
    /** The workspaces whose defaults can be edited. Director has everything. */
    public const ROLES = ['teacher', 'chores', 'kitchen'];

    public const AREAS = [
        'children' => 'Children',
        'attendance' => 'Attendance',
        'families' => 'Families',
        'schedule' => 'Schedule',
        'staff' => 'Staff',
        'time' => 'Time & pay',
        'kitchen' => 'Kitchen & chores',
        'centre' => 'Calendar & reports',
    ];

    /**
     * key => [area, label, what it opens, routes, defaults, grantable].
     *  - routes: names; a trailing * covers its group. An exact name wins
     *    over a group, a longer group over a shorter one.
     *  - defaults: the roles that have it before anyone edits anything.
     *  - grantable false: owner only, shown but never given to anyone.
     */
    public const CATALOGUE = [
        // ---- Children
        'children.view' => ['children', 'View children', 'The children list and each child\'s record (own rooms).',
            ['children.index', 'children.show', 'children.photo', 'children.export', 'children.overview', 'children.comments', 'children.card', 'people.show', 'people.search'],
            ['teacher'], true],
        'children.edit' => ['children', 'Edit child records', 'Details, health, alerts, notes, documents, family contacts and payments.',
            ['children.edit', 'children.update', 'children.alerts.*', 'children.notes.*', 'children.documents.*', 'children.photo.update', 'children.people', 'children.people.flags', 'children.people.order', 'people.store', 'people.update', 'people.destroy', 'people.link', 'people.unlink', 'children.payments.*', 'children.billing-account', 'children.health', 'children.enrollment-note'],
            ['teacher'], true],
        'children.enroll' => ['children', 'Enroll & import children', 'Add a child, import enrollment forms and spreadsheets.',
            ['children.create', 'children.store', 'children.start', 'children.duplicate-check', 'children.import', 'children.import.*', 'children.document-import.*'],
            [], true],
        'children.status' => ['children', 'Withdraw, re-enroll & move rooms', 'Withdraw, re-enroll, archive or move a child to another room.',
            ['children.withdraw', 'children.reenroll', 'children.cancel', 'children.archive', 'children.unarchive', 'children.room'],
            [], true],

        // ---- Attendance
        'attendance.take' => ['attendance', 'Attendance register', 'The attendance week, sign-ins, register comments and month sheets.',
            ['attendance.*', 'attendances.comments.*', 'comments.export', 'health.codes'],
            ['teacher'], true],
        'checkin.use' => ['attendance', 'Teacher Attendance (check-in)', 'Check children in and out, health checks and the comments log.',
            ['check-in.*', 'comments.index'],
            ['teacher', 'chores'], true],

        // ---- Families
        'messages.send' => ['families', 'Messages', 'Read and send messages to families.',
            ['messages.*'],
            ['teacher', 'chores', 'kitchen'], true],
        'parent-app.invite' => ['families', 'Family app invites', 'The Family app page: invite codes, letters and texts.',
            ['parent-app.*', 'children.people.invite-code', 'children.people.app-parent'],
            [], true],

        // ---- Schedule
        'schedule.view' => ['schedule', 'View the staff schedule', 'The whole floor\'s week.',
            ['staff-schedule.index', 'staff-schedule.generate'],
            ['teacher', 'chores'], true],
        'schedule.build' => ['schedule', 'Build & publish the schedule', 'Change shifts, publish the week, room hours and scheduling rules.',
            ['staff-schedule.publish', 'staff-schedule.day', 'staff-schedule.preview', 'staff-schedule.apply', 'staff-schedule.time-off', 'staff-schedule.print', 'room-schedule.*', 'attendance.schedule.classroom', 'teachers.rules.*'],
            [], true],

        // ---- Staff
        'staff.view' => ['staff', 'View staff', 'The Staff page, Who\'s where and the staff lists (read only).',
            ['staff.index', 'staff.show', 'staff.export', 'staff.attendance.export', 'staff.presence', 'staff.presence.resolve', 'teachers.index', 'teachers.show'],
            [], true],
        'staff.edit' => ['staff', 'Edit staff, passwords & roles', 'Change staff records, passwords, cards, roles and permissions.',
            ['staff.update', 'staff.password', 'staff.time-off.*', 'staff.card.*', 'staff.kiosk', 'teachers.*', 'departments.*', 'staff.permissions.*'],
            [], false],

        // ---- Time & pay
        'leave.approve' => ['time', 'Approve leave', 'Leave requests and balances.',
            ['leave.requests', 'leave.approve', 'leave.deny', 'leave.revoke', 'leave.balances', 'leave.adjust', 'leave.accrue'],
            [], true],
        'timesheets.approve' => ['time', 'Staff attendance & timesheets', 'Fix punches, approve timesheets and staff reports.',
            ['timesheets.*', 'staff.timesheets', 'staff.timesheets.*', 'staff.reports', 'staff.reports.*'],
            [], true],
        'payroll.run' => ['time', 'Payroll', 'Pay slips and pay.',
            ['payroll.*'],
            [], false],

        // ---- Kitchen & chores
        'kitchen.use' => ['kitchen', 'Kitchen', 'Meals, the kitchen list, fridge log and stock.',
            ['kitchen.*'],
            ['teacher', 'kitchen'], true],
        'chores.do' => ['kitchen', 'Do chores', 'Tick off today\'s chores.',
            ['chores.index', 'chores.toggle'],
            ['teacher', 'chores'], true],
        'chores.manage' => ['kitchen', 'Manage the chores list', 'Add, change and remove chores.',
            ['chores.store', 'chores.update', 'chores.destroy'],
            [], true],

        // ---- Calendar & reports
        'calendar.view' => ['centre', 'Calendar & floor plan', 'The center calendar and floor plan (read only).',
            ['calendar.index', 'floor-plan.index'],
            ['teacher'], true],
        'calendar.edit' => ['centre', 'Edit calendar & holidays', 'Add events, closed days and holidays.',
            ['calendar.store', 'calendar.update', 'calendar.destroy', 'calendar.move', 'holidays.*'],
            [], true],
        'reports.view' => ['centre', 'Reports', 'Open and download reports.',
            ['reports.index', 'reports.export'],
            ['teacher'], true],
        'reports.edit' => ['centre', 'Edit reports & UPK emails', 'Change report cells and send UPK emails.',
            ['reports.sheet.cell', 'reports.upk-email.*'],
            [], true],
        'settings.manage' => ['centre', 'Settings', 'Center settings, rooms, administrators.',
            ['settings.*'],
            [], false],
    ];


    /* ------------------------------------------------------------ lookup */

    /** Off (the default since 22 Dec 2026): plain role access, no page. See config daycare.permissions. */
    public static function enabled(): bool
    {
        return (bool) config('daycare.permissions.enabled', false);
    }

    public static function exists(string $permission): bool
    {
        return isset(self::CATALOGUE[$permission]);
    }

    public static function label(string $permission): string
    {
        return self::CATALOGUE[$permission][1] ?? $permission;
    }

    public static function grantable(string $permission): bool
    {
        return (bool) (self::CATALOGUE[$permission][5] ?? false);
    }

    /** The permission a route belongs to, or null when none names it. */
    public static function forRoute(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        $best = null;
        $bestLength = -1;
        foreach (self::CATALOGUE as $key => $entry) {
            foreach ($entry[3] as $pattern) {
                if ($pattern === $name) {
                    return $key;
                }
                if (str_ends_with($pattern, '*') && str_starts_with($name, $prefix = substr($pattern, 0, -1)) && strlen($prefix) > $bestLength) {
                    $best = $key;
                    $bestLength = strlen($prefix);
                }
            }
        }

        return $best;
    }

    /* ---------------------------------------------------------- defaults */

    /** The built-in default for a role: today's access. */
    public static function builtInDefaults(string $role): array
    {
        return array_keys(array_filter(self::CATALOGUE, fn ($entry) => in_array($role, $entry[4], true)));
    }

    /** What a role has by default, after the owner's edits. */
    public static function defaultsFor(string $role): array
    {
        if (! in_array($role, self::ROLES, true)) {
            return [];
        }
        if (! self::enabled()) {
            return self::builtInDefaults($role);
        }

        $defaults = self::memo('defaults', function () {
            $all = [];
            if (self::ready()) {
                foreach (DB::table('role_permissions')->get() as $row) {
                    $all[$row->role] = array_values(array_filter(
                        (array) json_decode((string) $row->permissions, true),
                        fn ($p) => is_string($p) && self::exists($p) && self::grantable($p),
                    ));
                }
            }

            return $all;
        });

        return $defaults[$role] ?? self::builtInDefaults($role);
    }

    /* --------------------------------------------------------- one person */

    /** This person's own changes: permission => allow|remove. */
    public static function overridesFor(User $user): array
    {
        if (! self::enabled()) {
            return [];
        }

        return self::memo('user.'.$user->id, fn () => self::ready()
            ? DB::table('user_permissions')->where('user_id', $user->id)->pluck('effect', 'permission')
                ->filter(fn ($effect, $p) => self::exists($p) && self::grantable($p) && in_array($effect, ['allow', 'remove'], true))
                ->all()
            : []);
    }

    /**
     * Whether $user, working as $role, has $permission. Director: always.
     * No role yet (a page before the picker): the account's main role.
     */
    public static function has(User $user, string $permission, ?string $role = null): bool
    {
        $role ??= StaffRoles::current($user);

        if ($role === 'director' || $role === null) {
            return $role === 'director' || $user->isAdminAccount();
        }
        if (! self::exists($permission) || ! self::grantable($permission)) {
            return false;
        }

        $own = self::overridesFor($user)[$permission] ?? null;
        if ($own !== null) {
            return $own === 'allow';
        }

        return in_array($permission, self::defaultsFor($role), true);
    }

    /** Everything $user has working as $role, in catalogue order. */
    public static function effective(User $user, string $role): array
    {
        return array_values(array_filter(array_keys(self::CATALOGUE), fn ($p) => self::has($user, $p, $role)));
    }

    /**
     * Whether this request's route is open to $user through a permission —
     * how a teacher given "Approve leave" gets past `role:admin`.
     */
    public static function grantsRoute(User $user, Request $request): bool
    {
        // Staff accounts only: a parent's or an unknown account is never
        // let past a role check by a permission.
        if (! self::enabled() || ! self::isStaff($user)) {
            return false;
        }

        $permission = self::forRoute($request->route()?->getName());
        $role = StaffRoles::active($user, $request) ?? (count($user->allowedRoles()) === 1 ? $user->allowedRoles()[0] : null);

        return $permission !== null && $role !== null && $role !== 'director' && self::has($user, $permission, $role);
    }

    /** A staff account (teacher or admin, as stored), the only kind permissions apply to. */
    public static function isStaff(User $user): bool
    {
        return in_array($user->getAttributes()['role'] ?? null, ['teacher', 'admin'], true);
    }

    /**
     * Whether $permission was taken away from what $role used to have: by
     * this person's own change, or by the owner editing the role. Only then
     * does the refusal name the permission; anything the role never had is
     * refused as before.
     */
    public static function takenAway(User $user, string $permission, string $role): bool
    {
        if (! self::enabled()) {
            return false;
        }

        return (self::overridesFor($user)[$permission] ?? null) === 'remove'
            || (in_array($permission, self::builtInDefaults($role), true) && ! self::has($user, $permission, $role));
    }

    /**
     * What the Access form shows for one person: their roles (bar
     * Director), what each role gives, their own changes and the result.
     */
    public static function accessFor(User $staff, ?User $by): array
    {
        $roles = self::rolesOf($staff);

        return [
            'roles' => $roles,
            'director' => in_array('director', $staff->allowedRoles(), true),
            'fromRole' => collect(self::CATALOGUE)->keys()->mapWithKeys(fn ($p) => [$p => array_values(array_filter($roles, fn ($r) => in_array($p, self::defaultsFor($r), true)))])->all(),
            // Shown as the select's value: a stored change that no longer
            // changes anything (the role now gives it anyway) shows as "Same as role".
            'own' => collect(self::overridesFor($staff))->map(fn ($e, $p) => self::normalise($staff, $p, $e) ?? 'default')->all(),
            'choices' => collect(self::CATALOGUE)->filter(fn ($e) => $e[5])->keys()->mapWithKeys(fn ($p) => [$p => self::choices($staff, $p)])->all(),
            'defaults' => collect($roles)->mapWithKeys(fn ($r) => [$r => self::defaultsFor($r)])->all(),
            'canManage' => self::canManage($by),
            'effective' => collect($roles)->mapWithKeys(fn ($r) => [$r => self::effective($staff, $r)])->all(),
        ];
    }

    /** The roles permissions apply to for this person (Director has everything). */
    public static function rolesOf(User $staff): array
    {
        return array_values(array_filter($staff->allowedRoles(), fn ($r) => in_array($r, self::ROLES, true)));
    }

    /**
     * The changes that mean something for this person (QA, 19 Dec 2026):
     * "allow" only when one of their roles doesn't already give it, "remove"
     * only when one of them does. A teacher-and-chores worker may see both.
     */
    public static function choices(User $staff, string $permission): array
    {
        $roles = self::rolesOf($staff);
        if (! self::grantable($permission) || $roles === []) {
            return [];
        }
        $giving = count(array_filter($roles, fn ($r) => in_array($permission, self::defaultsFor($r), true)));

        return array_values(array_filter([
            $giving < count($roles) ? 'allow' : null,
            $giving > 0 ? 'remove' : null,
        ]));
    }

    /** allow|remove, or null when it changes nothing (or isn't allow|remove). */
    public static function normalise(User $staff, string $permission, ?string $effect): ?string
    {
        return in_array($effect, self::choices($staff, $permission), true) ? $effect : null;
    }

    /** Every permission that can be given to someone: the form's rows with a select. */
    public static function grantableKeys(): array
    {
        return array_keys(array_filter(self::CATALOGUE, fn ($e) => $e[5]));
    }

    /* ------------------------------------------------------------ saving */

    /**
     * Save one person's changes. $wanted is permission => default|allow|remove.
     * Returns the list of changes as "+ Label" / "− Label" lines.
     */
    public static function saveFor(User $staff, array $wanted, User $by): array
    {
        $before = self::overridesFor($staff);
        $changes = [];

        DB::transaction(function () use ($staff, $wanted, $by, $before, &$changes) {
            foreach ($wanted as $permission => $effect) {
                if (! self::exists($permission) || ! self::grantable($permission)) {
                    continue;
                }
                // A no-op (allow what the role gives, remove what it doesn't)
                // is stored as nothing — the safety net under the form.
                $effect = self::normalise($staff, $permission, is_string($effect) ? $effect : null);
                $was = $before[$permission] ?? null;
                if ($effect === $was) {
                    continue;
                }

                if ($effect === null && self::normalise($staff, $permission, $was) === null) {
                    // A stored change that already changed nothing: tidied away quietly.
                    DB::table('user_permissions')->where('user_id', $staff->id)->where('permission', $permission)->delete();
                } elseif ($effect === null) {
                    DB::table('user_permissions')->where('user_id', $staff->id)->where('permission', $permission)->delete();
                    $changes[] = '↺ '.self::label($permission).' (back to role default)';
                } else {
                    DB::table('user_permissions')->updateOrInsert(
                        ['user_id' => $staff->id, 'permission' => $permission],
                        ['effect' => $effect, 'set_by' => $by->id, 'updated_at' => now(), 'created_at' => now()],
                    );
                    $changes[] = ($effect === 'allow' ? '+ ' : '− ').self::label($permission);
                }
            }
        });

        self::forget();

        return $changes;
    }

    /** Save a role's defaults. Returns "+ Label" / "− Label" lines. */
    public static function saveDefaults(string $role, array $permissions, User $by): array
    {
        abort_unless(in_array($role, self::ROLES, true), 404);

        $was = self::defaultsFor($role);
        $now = array_values(array_filter(array_keys(self::CATALOGUE), fn ($p) => self::grantable($p) && in_array($p, $permissions, true)));

        $changes = array_merge(
            array_map(fn ($p) => '+ '.self::label($p), array_values(array_diff($now, $was))),
            array_map(fn ($p) => '− '.self::label($p), array_values(array_diff($was, $now))),
        );

        if ($changes !== []) {
            DB::table('role_permissions')->updateOrInsert(
                ['role' => $role],
                ['permissions' => json_encode($now), 'updated_by' => $by->id, 'updated_at' => now(), 'created_at' => now()],
            );
        }

        self::forget();

        return $changes;
    }

    /** Put a role back to the built-in defaults (today's access). */
    public static function resetDefaults(string $role): void
    {
        DB::table('role_permissions')->where('role', $role)->delete();
        self::forget();
    }

    /**
     * Any administrator working as Director sets roles and permissions
     * (Jordan, 19 Dec 2026). Safe to share: owner-only permissions can
     * never be given, and Director keeps everything whatever is removed.
     * An admin who picked Teacher today is a teacher for the request
     * (User::$workingAs), so isAdmin() is false and they cannot.
     */
    public static function canManage(?User $by): bool
    {
        return $by !== null && $by->isAdmin();
    }

    /* ------------------------------------------------------------ memo */

    /** Kept on the request, so each request reads afresh (tests run many per process). */
    private static function memo(string $key, \Closure $load): array
    {
        if (! app()->bound('request')) {
            return $load();
        }
        $bag = app('request')->attributes;
        $memo = $bag->get('permissions.memo', []);
        if (! array_key_exists($key, $memo)) {
            $memo[$key] = $load();
            $bag->set('permissions.memo', $memo);
        }

        return $memo[$key];
    }

    public static function forget(): void
    {
        if (app()->bound('request')) {
            app('request')->attributes->remove('permissions.memo');
        }
    }

    private static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('user_permissions') && Schema::hasTable('role_permissions');
    }
}
