<?php

namespace App\Services;

use App\Models\LoginEvent;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Setting what a staff account signs in as (Jordan, 11 Dec 2026), from the
 * Teachers form, the Staff page's Details tab and Settings › Administrators.
 *
 * Teacher, Kitchen and Chores are all teacher accounts — they stay on the
 * roster, the timesheets and payroll — told apart by users.login_type.
 * Director makes the account an admin with users.login_type 'director',
 * which by User::isOwner() is the owner's access, Settings included; so
 * only the owner may hand it out, and an office admin who tries is refused.
 *
 * QA B-34 (Dec 2026): Director used to be written into the job too (job_role
 * = Director), so a login change rewrote the job, and an admin could never
 * be set back — admins were skipped here. Now the login and the job are
 * separate fields that never change each other, and choosing Teacher,
 * Kitchen or Chores for an admin removes the admin access: the director's
 * call only, confirmed, never the last director or administrator, and
 * written to the activity log. Access goes at once — every director page
 * and the kiosk's tablet-setup PIN check the account on each request.
 */
class LoginTypes
{
    /** An office admin's login: an admin who is not the director. Shown, never chosen. */
    public const OFFICE = 'office';

    /** Values a form may send. */
    public static function options(): array
    {
        return [...array_keys(User::LOGIN_TYPES), self::OFFICE];
    }

    /** Who may choose Director for somebody, or take admin access away. */
    public static function canGrantDirector(?User $by): bool
    {
        return $by !== null && $by->isOwner();
    }

    /**
     * Apply a type a form sent. Null (the form did not offer the choice) and
     * the type the account already has change nothing; "office" keeps an
     * office admin as they are. $confirmed is the "yes, remove admin access"
     * answer the forms ask for before an admin is set back.
     */
    public function apply(User $staff, ?string $type, User $by, bool $confirmed = false, ?string $base = null): void
    {
        if ($type === null || $type === '' || $type === self::OFFICE || $type === $staff->loginType()) {
            return;
        }

        if ($type === 'director') {
            if (! self::canGrantDirector($by)) {
                throw ValidationException::withMessages([
                    'login_type' => 'Only the director can give someone a Director login.',
                ]);
            }

            $was = $staff->loginTypeLabel();
            // B-36: Director goes on top of what they already do. Their base
            // (teacher, chores or kitchen) is kept, so it stays a choice.
            $keep = in_array($base, User::BASE_ROLES, true) ? $base : $staff->baseRole();
            $staff->forceFill(['role' => 'admin', 'login_type' => 'director', 'base_role' => $keep])->save();
            self::recordAccess(LoginEvent::ADMIN_GRANTED, $staff, $by, $was);
            AuditTrail::record('admin_granted', 'Gave '.$staff->name.' a Director login (admin access)', $staff, $staff->name, ['user_id' => $staff->id], $by);

            return;
        }

        $limited = in_array($type, User::LIMITED_LOGIN_TYPES, true) ? $type : null;

        if ($staff->isAdmin()) {
            $this->removeAdmin($staff, $limited, $by, $confirmed);

            return;
        }

        $staff->forceFill(['login_type' => $limited])->save();
    }

    /**
     * Admin access given or taken away, as a row in Settings › Login history
     * and on the person's staff record (B-34 follow-up, Dec 2026): who did
     * it, whose account, from what to what, when and from where. Every way in
     * — the staff record, the Teachers form, Settings › Administrators —
     * comes through apply(), so each change is written exactly once here.
     */
    private static function recordAccess(string $outcome, User $staff, User $by, string $was): void
    {
        LoginEvent::create([
            'user_id' => $staff->id,
            'by_user_id' => $by->id,
            'email' => $staff->email,
            'outcome' => $outcome,
            'method' => 'access',
            'detail' => mb_substr($was.' → '.$staff->loginTypeLabel(), 0, 120),
            'ip_address' => request()?->ip(),
            'user_agent' => mb_substr((string) request()?->userAgent(), 0, 255) ?: null,
        ]);
    }

    /** Why this admin's access may not be taken away, or null when it may. */
    public static function removalRefused(User $staff, ?User $by): ?string
    {
        if (! self::canGrantDirector($by)) {
            return 'Only the director can remove admin access.';
        }

        $others = User::query()->where('role', 'admin')->whereKeyNot($staff->id)->get();

        if ($others->isEmpty()) {
            return $staff->name.' is the only administrator. Make someone else an administrator first.';
        }

        if ($staff->isOwner() && ! $others->contains(fn (User $u) => $u->isOwner())) {
            return $staff->name.' is the last director. Give someone else a Director login first.';
        }

        return null;
    }

    private function removeAdmin(User $staff, ?string $limited, User $by, bool $confirmed): void
    {
        if ($refused = self::removalRefused($staff, $by)) {
            throw ValidationException::withMessages(['login_type' => $refused]);
        }

        if (! $confirmed) {
            throw ValidationException::withMessages([
                'login_type' => ($staff->is($by) ? 'This removes your own admin access. ' : '')
                    .'Confirm removing '.$staff->name.'’s admin access to save this.',
            ]);
        }

        $was = $staff->loginTypeLabel();
        // Pay access is an admin's permission only (User::canViewPay).
        $staff->forceFill(['role' => 'teacher', 'login_type' => $limited, 'base_role' => null, 'can_view_pay' => false])->save();

        self::recordAccess(LoginEvent::ADMIN_REMOVED, $staff, $by, $was);
        AuditTrail::record('admin_removed', 'Removed admin access from '.$staff->name.' ('.$was.' → '.$staff->loginTypeLabel().')'
            .($staff->is($by) ? ' — their own' : ''), $staff, $staff->name, ['user_id' => $staff->id, 'from' => $was, 'to' => $staff->loginTypeLabel()], $by);
    }
}