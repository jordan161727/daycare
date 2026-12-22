<?php

namespace App\Services;

use App\Models\RoleLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Which workspaces a member of staff may work in today, and which one they
 * are in (Dec 2026, "teacher sign-in with role selection").
 *
 *  - users.allowed_roles is the one list of workspaces an account may pick:
 *    any of chores, kitchen, director (WORKSPACES). It is kept in step with
 *    the account on every save (normalize): director is there exactly when
 *    the account is an admin, and a Kitchen or Chores account always has its
 *    own. An administrator keeps full access.
 *  - Teacher is not a workspace but the account's base (Jordan, 17 Dec
 *    2026): a classroom teacher — an account that is neither an admin nor
 *    Kitchen- or Chores-only — always has it, and sees any workspaces ticked
 *    for them beside it on the picker.
 *  - The Staff form sets both: a "Classroom teacher" box for the base and
 *    one box per workspace (applyForm). Director goes through LoginTypes, so
 *    only the director grants or removes it, never the last one.
 *  - After signing in, one allowed role goes straight to its page; more than
 *    one goes to the role picker (/choose-role). The choice is kept in the
 *    session as `active_role`, checked against the account on every request
 *    (App\Http\Middleware\RequireWorkspace), and logged in role_logs.
 */
class StaffRoles
{
    public const ROLES = [
        'teacher' => 'Teacher',
        'chores' => 'Chores',
        'kitchen' => 'Kitchen',
        'director' => 'Director',
    ];

    /** What each role is for, on the picker. */
    public const BLURBS = [
        'teacher' => 'Attendance, children, the calendar and messages for your rooms.',
        'chores' => 'Today\'s jobs, Teacher Attendance, the schedule and messages.',
        'kitchen' => 'Meals, allergies, fridge temperatures and stock.',
        'director' => 'Everything: staff, reports, settings and every room.',
    ];

    /** Where each role lands. */
    public const HOMES = [
        'teacher' => 'dashboard',
        'chores' => 'chores.index',
        'kitchen' => 'kitchen.index',
        'director' => 'dashboard',
    ];

    /** What users.allowed_roles may hold. */
    public const WORKSPACES = ['chores', 'kitchen', 'director'];

    public const SESSION_KEY = 'active_role';

    /** The role an account's login type gives it: its main role. */
    public static function primaryFor(User $user): string
    {
        if ($user->isAdminAccount()) {
            return 'director';
        }

        return $user->baseRole() ?? 'teacher';
    }

    /**
     * Every role this account may pick, in the picker's order. Read from the
     * account on each request, so a role taken away on the Staff page is gone
     * at the next click.
     *
     * @return array<int, string>
     */
    public static function allowedFor(User $user): array
    {
        $roles = self::normalize($user);
        if (self::isClassroomTeacher($user)) {
            $roles[] = 'teacher';
        }

        return array_values(array_filter(array_keys(self::ROLES), fn (string $role) => in_array($role, $roles, true)));
    }

    /**
     * The teacher base: an account whose own role is Classroom teacher —
     * with or without Director on top (B-36, Dec 2026).
     */
    public static function isClassroomTeacher(User $user): bool
    {
        return $user->baseRole() === 'teacher';
    }

    /**
     * The account's workspaces as users.allowed_roles should hold them: the
     * stored (or given) chores and kitchen, the account's own Kitchen or
     * Chores, and director exactly when it is an admin.
     *
     * @param  array<int, string>|null  $ticked
     * @return array<int, string>
     */
    public static function normalize(User $user, ?array $ticked = null): array
    {
        $roles = array_intersect($ticked ?? (is_array($user->allowed_roles) ? $user->allowed_roles : []), ['chores', 'kitchen']);
        // The account's own Kitchen or Chores, under Director too (B-36).
        if (in_array($base = $user->baseRole(), User::LIMITED_LOGIN_TYPES, true)) {
            $roles[] = $base;
        }
        if ($user->isAdminAccount()) {
            $roles[] = 'director';
        }

        return array_values(array_filter(self::WORKSPACES, fn (string $role) => in_array($role, $roles, true)));
    }

    public static function label(?string $role): string
    {
        return self::ROLES[$role] ?? 'Staff';
    }

    public static function home(string $role): string
    {
        return self::HOMES[$role] ?? 'dashboard';
    }

    /** The role this request is working in, if it is still one the account may use. */
    public static function active(?User $user, ?Request $request = null): ?string
    {
        if (! $user || ! ($request ?? request())->hasSession()) {
            return null;
        }

        $role = ($request ?? request())->session()->get(self::SESSION_KEY);

        return is_string($role) && in_array($role, self::allowedFor($user), true) ? $role : null;
    }

    /** The role a page should behave as: the active one, else the main one. */
    public static function current(?User $user): ?string
    {
        return $user ? (self::active($user) ?? self::primaryFor($user)) : null;
    }

    /** The one this person picked last time, to pre-select on the picker. */
    public static function lastPicked(User $user): ?string
    {
        if (! self::logReady()) {
            return null;
        }

        return RoleLog::where('staff_id', $user->id)->latest('started_at')->latest('id')->value('role');
    }

    /**
     * Start working as $role: in the session, and a new row in role_logs,
     * closing the one before. The role must be one the account may use.
     */
    public static function start(User $user, string $role, Request $request): void
    {
        abort_unless(in_array($role, self::allowedFor($user), true), 403, 'That role is not one of yours.');

        $request->session()->put(self::SESSION_KEY, $role);

        if (! self::logReady()) {
            return;
        }

        DB::transaction(function () use ($user, $role) {
            self::closeOpen($user);
            RoleLog::create(['staff_id' => $user->id, 'role' => $role, 'started_at' => now()]);
        });
    }

    /** Signing out, or switching: the open row is closed. */
    public static function end(User $user, Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
        if (self::logReady()) {
            self::closeOpen($user);
        }
    }

    /**
     * Someone removed their own admin access (staff record or Settings ›
     * Administrators): the page they were on is a director's, so they go to
     * the home of the role they still have — their own base if they have one
     * — already working in it, and are told so.
     */
    public static function afterOwnAdminRemoved(Request $request): \Illuminate\Http\RedirectResponse
    {
        $user = $request->user()->refresh();
        $allowed = self::allowedFor($user);
        $role = in_array($user->baseRole(), $allowed, true) ? $user->baseRole() : ($allowed[0] ?? 'teacher');

        self::start($user, $role, $request);

        return redirect()->route(self::home($role))
            ->with('success', 'Your admin access was removed. You’re now working as '.self::label($role).'.');
    }

    /* ------------------------------------------- picked at the time clock */

    /**
     * The workspaces a person may pick at the staff time clock when they
     * clock in (Dec 2026): Kitchen and Chores, whichever the account holds.
     * Director is never offered there — it needs the password, and a wall
     * tablet is not where anybody types one.
     *
     * @return array<int, string>
     */
    public static function kioskChoices(User $user): array
    {
        return array_values(array_intersect(self::allowedFor($user), ['kitchen', 'chores']));
    }

    /** Clocked in as $role at the time clock: today's workspace, logged as such. */
    public static function pickAtKiosk(User $user, string $role): void
    {
        abort_unless(in_array($role, self::kioskChoices($user), true), 403, 'That role is not one of yours.');

        if (! self::kioskLogReady()) {
            return;
        }

        DB::transaction(function () use ($user, $role) {
            self::closeOpen($user);
            RoleLog::create(['staff_id' => $user->id, 'role' => $role, 'source' => RoleLog::SOURCE_KIOSK, 'started_at' => now()]);
        });
    }

    /** Clocked out at the time clock: a workspace picked there ends with the day. */
    public static function endKioskPick(User $user): void
    {
        if (self::kioskLogReady()) {
            RoleLog::where('staff_id', $user->id)->whereNull('ended_at')->where('source', RoleLog::SOURCE_KIOSK)
                ->update(['ended_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * The workspace this person picked at the time clock today and is still
     * in, while the account still holds it; null otherwise. Signing in goes
     * straight there instead of to the picker.
     */
    public static function pickedAtKioskToday(User $user): ?string
    {
        if (! self::kioskLogReady()) {
            return null;
        }

        $role = RoleLog::where('staff_id', $user->id)->whereNull('ended_at')->where('source', RoleLog::SOURCE_KIOSK)
            ->where('started_at', '>=', today())->latest('started_at')->latest('id')->value('role');

        return $role !== null && in_array($role, self::kioskChoices($user), true) ? $role : null;
    }

    /** role_logs.source is there (a site that has not migrated yet simply has no kiosk picks). */
    private static function kioskLogReady(): bool
    {
        static $ready = null;

        return $ready ??= self::logReady() && rescue(fn () => Schema::hasColumn('role_logs', 'source'), false, false);
    }

    private static function closeOpen(User $user): void
    {
        RoleLog::where('staff_id', $user->id)->whereNull('ended_at')->update(['ended_at' => now(), 'updated_at' => now()]);
    }

    private static function logReady(): bool
    {
        static $ready = null;

        return $ready ??= rescue(fn () => Schema::hasTable('role_logs'), false, false);
    }

    /**
     * Apply the Staff form's roles: the "Classroom teacher" box and the
     * Chores, Kitchen and Director boxes. Server-side rules, whatever the
     * form showed: only an admin edits roles (the routes are admin-only too);
     * Director is granted or removed through LoginTypes — the director's call
     * only, removal confirmed, never the last director or administrator.
     * A form that did not send the boxes (an older one, or Settings) keeps
     * the old single login type.
     */
    public static function applyForm(User $staff, Request $request, ?string $loginType, User $by, bool $confirmed = false): void
    {
        abort_unless($by->isAdmin(), 403, 'Only an administrator can change what staff work as.');

        if (! $request->boolean('allowed_roles_sent')) {
            app(LoginTypes::class)->apply($staff, $loginType, $by, $confirmed);

            return;
        }

        $ticked = array_values(array_intersect(self::WORKSPACES, (array) $request->input('allowed_roles', [])));
        $limited = array_values(array_intersect(['chores', 'kitchen'], $ticked));
        // The Director box is only on the form for the director; anyone
        // else's form leaves an admin an admin and a teacher a teacher.
        $wantsDirector = $request->boolean('director_shown') ? in_array('director', $ticked, true) : $staff->isAdminAccount();

        // B-36 (Dec 2026): the base — Classroom teacher, else the first of
        // Chores and Kitchen — and Director are separate. Director is added
        // on top of the base, never in place of it.
        $base = $request->boolean('classroom_teacher') ? 'teacher' : ($limited[0] ?? null);
        if ($base === null && ! $wantsDirector) {
            throw ValidationException::withMessages([
                'allowed_roles' => 'Tick Classroom teacher, or at least one of Chores and Kitchen, so '.$staff->name.' has somewhere to work.',
            ]);
        }

        $before = self::allowedFor($staff->refresh());

        if ($wantsDirector && ! $staff->isAdminAccount()) {
            app(LoginTypes::class)->apply($staff, 'director', $by, $confirmed, $base);
        } elseif (! $wantsDirector) {
            // Admin access removed (confirmed, never the last one), or a
            // teacher's base changed: login_type is the base again.
            app(LoginTypes::class)->apply($staff, $base, $by, $confirmed);
        }

        // Still a Director: the base underneath is what the form says.
        $staff->refresh();
        if ($staff->isAdminAccount()) {
            $staff->forceFill(['base_role' => $base])->save();
        }
        $staff->refresh();
        $staff->forceFill(['allowed_roles' => self::normalize($staff, $limited)])->save();
        $after = self::allowedFor($staff);

        if ($after !== $before) {
            AuditTrail::record('roles_changed', $staff->name.' may now work as '.implode(', ', array_map(fn ($r) => self::label($r), $after)), $staff, $staff->name, ['roles' => $after, 'was' => $before], $by);
        }
    }

    /** Roles that make a classroom teacher (Jordan, 23 Dec 2026). */
    public const TEACHING_JOBS = ['Lead Teacher', 'Assistant', 'Floater', 'Substitute'];

    /**
     * What a Role on the staff form gives (Jordan, 23 Dec 2026), which
     * replaced the "Works as" boxes:
     *  - a teaching Role: a classroom teacher, nothing else. Chores is not a
     *    person — any teacher does chores for a few minutes, picked as a
     *    place on the room tablet.
     *  - Kitchen: a Kitchen-only login, clocked in at the door with no room.
     *  - Director: admin access, the director's own (Settings and all).
     *  - Administrator: admin access, the office's.
     * Null for "Not set": the form leaves access as it is.
     */
    public static function accessForJob(?string $job): ?string
    {
        return match (true) {
            in_array($job, self::TEACHING_JOBS, true) => 'teacher',
            $job === 'Kitchen' || $job === 'Cook' => 'kitchen',
            $job === 'Director' => 'director',
            $job === 'Administrator' => 'office',
            default => null,
        };
    }

    /**
     * Apply the Role the staff form sent: access follows it (23 Dec 2026).
     * Admin access goes through LoginTypes as before — given only by the
     * director, its removal confirmed, never the last director or admin.
     * "Not set" changes nothing, so a record saved without a Role keeps
     * whatever access it has.
     */
    public static function applyJobRole(User $staff, ?string $job, User $by, bool $confirmed = false): void
    {
        abort_unless($by->isAdmin(), 403, 'Only an administrator can change what staff work as.');

        $access = self::accessForJob($job);
        if ($access === null) {
            return;
        }

        $before = self::allowedFor($staff->refresh());
        $types = app(LoginTypes::class);

        if ($access === 'director' || $access === 'office') {
            $refuse = fn (string $why) => throw ValidationException::withMessages(['job_role' => $why]);
            if (! $staff->isAdminAccount()) {
                if (! LoginTypes::canGrantDirector($by)) {
                    $refuse('Only the director can make someone a Director or Administrator.');
                }
                $types->apply($staff, 'director', $by, $confirmed);
                $staff->refresh();
            }

            // Director is the owner's login; Administrator is the office's.
            $loginType = $access === 'director' ? 'director' : null;
            if ($staff->isOwner() !== ($access === 'director')) {
                if (! LoginTypes::canGrantDirector($by)) {
                    $refuse('Only the director can change a Director or Administrator.');
                }
                $staff->forceFill(['login_type' => $loginType])->save();
            }
            $staff->forceFill(['base_role' => null])->save();
        } else {
            // Admin access taken away here is confirmed on the form first.
            $types->apply($staff, $access === 'kitchen' ? 'kitchen' : 'teacher', $by, $confirmed);
            $staff->refresh();
            if (! $staff->isAdminAccount()) {
                $staff->forceFill(['login_type' => $access === 'kitchen' ? 'kitchen' : null])->save();
            }
        }

        $staff->refresh();
        // Never leave the centre without a director. The Role is saved before
        // this runs, so the check is on the outcome; the caller's transaction
        // undoes the whole save.
        if (! User::query()->where('role', 'admin')->get()->contains(fn (User $u) => $u->isOwner())) {
            throw ValidationException::withMessages(['job_role' => $staff->name.' is the last director. Make someone else Director first.']);
        }

        $staff->forceFill(['allowed_roles' => self::normalize($staff, [])])->save();
        $after = self::allowedFor($staff->refresh());

        if ($after !== $before) {
            AuditTrail::record('roles_changed', $staff->name.' may now work as '.implode(', ', array_map(fn ($r) => self::label($r), $after)).' (Role: '.$job.')', $staff, $staff->name, ['roles' => $after, 'was' => $before, 'job_role' => $job], $by);
        }
    }

    /**
     * Where the front door clocks this person in without asking for a room
     * (23 Dec 2026): Kitchen staff to the Kitchen, administrators to Admin.
     * Null for everyone else, who picks a room as before.
     */
    public static function clocksInAt(User $user): ?string
    {
        if ($user->isAdminAccount()) {
            return 'admin';
        }

        return $user->baseRole() === 'kitchen' ? 'kitchen' : null;
    }

    /**
     * Bring every account's allowed_roles to today's form (the migrations'
     * step, and a test's): only chores, kitchen and director, in step with
     * the account. An earlier "teacher" tick on a Kitchen or Chores account
     * meant they also teach, so that account becomes a classroom teacher
     * keeping its workspace.
     */
    public static function backfill(): int
    {
        $n = 0;
        User::query()->each(function (User $user) use (&$n) {
            $stored = is_array($user->allowed_roles) ? $user->allowed_roles : null;
            $limited = in_array($user->login_type, User::LIMITED_LOGIN_TYPES, true) && ! $user->isAdminAccount();
            $ticked = $stored ?? [];

            if ($limited && in_array('teacher', $ticked, true)) {
                $ticked[] = $user->login_type;
                $user->login_type = null;
            }

            $roles = self::normalize($user, $ticked);
            if ($stored !== $roles || $user->isDirty('login_type')) {
                $user->forceFill(['allowed_roles' => $roles])->saveQuietly();
                $n++;
            }
        });

        return $n;
    }
}
