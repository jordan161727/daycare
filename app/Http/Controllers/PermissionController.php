<?php

namespace App\Http\Controllers;

use App\Models\LoginEvent;
use App\Models\User;
use App\Services\AuditTrail;
use App\Services\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Permissions (Dec 2026, App\Services\Permissions): the owner sets what each
 * role gets by default (Settings › Roles & permissions) and changes one
 * person's on their staff record (the Access tab).
 */
class PermissionController extends Controller
{
    /** Settings › Roles & permissions. */
    public function index(Request $request)
    {
        self::switchedOn();
        return view('settings.permissions', [
            'tab' => 'permissions',
            'canManage' => Permissions::canManage($request->user()),
            'defaults' => collect(Permissions::ROLES)->mapWithKeys(fn ($r) => [$r => Permissions::defaultsFor($r)])->all(),
            'builtIn' => collect(Permissions::ROLES)->mapWithKeys(fn ($r) => [$r => Permissions::builtInDefaults($r)])->all(),
            'edited' => DB::table('role_permissions')->pluck('updated_at', 'role')->all(),
            // Every staff account, to pick one and set its permissions here.
            'accounts' => User::whereIn('role', ['teacher', 'admin'])->orderBy('name')->get(),
            'changed' => DB::table('user_permissions')->select('user_id', DB::raw('count(*) as n'))->groupBy('user_id')->pluck('n', 'user_id'),
        ]);
    }

    public function updateDefaults(Request $request)
    {
        self::switchedOn();
        abort_unless(Permissions::canManage($request->user()), 403, 'Only an administrator can change roles and permissions.');

        $data = $request->validate([
            'role' => ['required', 'in:'.implode(',', Permissions::ROLES)],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'in:'.implode(',', array_keys(Permissions::CATALOGUE))],
            'reset' => ['nullable', 'boolean'],
        ]);

        $role = $data['role'];
        $label = \App\Services\StaffRoles::label($role);

        if ($request->boolean('reset')) {
            $was = Permissions::defaultsFor($role);
            Permissions::resetDefaults($role);
            $changes = $this->diff($was, Permissions::defaultsFor($role));
        } else {
            $changes = Permissions::saveDefaults($role, $data['permissions'] ?? [], $request->user());
        }

        if ($changes === []) {
            return redirect()->route('settings.permissions')->with('success', 'Nothing changed for '.$label.'.');
        }

        AuditTrail::record('role_perms_changed', $label.' role: '.implode(', ', $changes), null, $label, ['role' => $role, 'changes' => $changes], $request->user());

        return redirect()->route('settings.permissions')
            ->with('success', $label.' role saved: '.implode(', ', $changes).'. Everyone working as '.$label.' sees it on their next click.');
    }

    /** One person's changes, from the Access tab on their staff record. */
    public function updateStaff(Request $request, User $staff)
    {
        self::switchedOn();
        abort_unless(in_array($staff->getAttributes()['role'] ?? null, ['teacher', 'admin'], true), 404);
        abort_unless(Permissions::canManage($request->user()), 403, 'Only an administrator can change permissions.');

        $wanted = $this->validatedOverrides($request);
        // Saved from Settings › Roles & permissions goes back there; from the
        // staff record, back to its Access tab.
        $back = $request->input('back') === 'settings'
            ? route('settings.permissions.person', $staff)
            : route('staff.show', [$staff, 'tab' => 'access']);
        $changes = Permissions::saveFor($staff, $wanted, $request->user());

        if ($changes === []) {
            return redirect()->to($back)->with('success', 'Nothing changed.');
        }

        $text = implode(', ', $changes);
        AuditTrail::record('perms_changed', $staff->name.': '.$text, $staff, $staff->name, ['changes' => $changes], $request->user());
        LoginEvent::create([
            'user_id' => $staff->id,
            'by_user_id' => $request->user()->id,
            'email' => $staff->email,
            'outcome' => LoginEvent::PERMISSIONS_CHANGED,
            'method' => 'access',
            'detail' => mb_substr($text, 0, 120),
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
        ]);

        return redirect()->to($back)
            ->with('success', 'Permissions saved for '.$staff->name.': '.$text.'. They\'ll see it on their next click.');
    }

    /**
     * permissions[<key>] = default|allow|remove, checked key by key (QA,
     * 19 Dec 2026). Done by hand: the keys hold dots, which Laravel's
     * `permissions.*` rule reads as nesting, so a bad value slipped past.
     * An unknown key, a Director-only one or a value off the list is a 422
     * (a redirect back with the errors, from a page).
     */
    private function validatedOverrides(Request $request): array
    {
        $input = $request->input('permissions', []);
        if ($input === null || $input === '') {
            return [];
        }
        if (! is_array($input)) {
            throw ValidationException::withMessages(['permissions' => 'Permissions must be a list.']);
        }

        $errors = [];
        foreach ($input as $key => $value) {
            $key = (string) $key;
            if (! Permissions::exists($key)) {
                $errors['permissions.'.$key] = 'There is no permission called "'.$key.'".';
            } elseif (! Permissions::grantable($key)) {
                $errors['permissions.'.$key] = Permissions::label($key).' is Director only and can\'t be given.';
            } elseif (! in_array($value, ['default', 'allow', 'remove'], true)) {
                $errors['permissions.'.$key] = 'Choose Same as role, Allowed or Removed for '.Permissions::label($key).'.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $input;
    }

    /** Settings › Roles & permissions › one account: the same Access form. */
    public function person(Request $request, User $staff)
    {
        self::switchedOn();
        abort_unless(Permissions::isStaff($staff), 404);

        return view('settings.permission-person', [
            'tab' => 'permissions',
            'person' => $staff,
            'access' => Permissions::accessFor($staff, $request->user()),
            'accessChanges' => LoginEvent::with('by')->where('user_id', $staff->id)->whereIn('outcome', LoginEvent::ACCESS_CHANGES)->latest('created_at')->latest('id')->take(10)->get(),
        ]);
    }

    /** Switched off (22 Dec 2026, config daycare.permissions): every page is a 404. */
    private static function switchedOn(): void
    {
        abort_unless(Permissions::enabled(), 404);
    }

    private function diff(array $was, array $now): array
    {
        return array_merge(
            array_map(fn ($p) => '+ '.Permissions::label($p), array_values(array_diff($now, $was))),
            array_map(fn ($p) => '− '.Permissions::label($p), array_values(array_diff($was, $now))),
        );
    }
}
