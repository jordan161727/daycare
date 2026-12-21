<?php

namespace App\Http\Controllers;

use App\Services\AuditTrail;
use App\Services\StaffRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Choose today's role" (Dec 2026): after signing in with more than one
 * allowed role, and from the top bar's Switch role. The role is checked here
 * against the account, never taken from anything the browser kept, and
 * Director asks for the password again (App\Services\StaffRoles).
 */
class RoleController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        $allowed = $user->allowedRoles();

        return view('auth.choose-role', [
            'roles' => $allowed,
            'current' => StaffRoles::active($user, $request),
            'preselect' => StaffRoles::active($user, $request) ?? (in_array($last = StaffRoles::lastPicked($user), $allowed, true) ? $last : $allowed[0]),
        ]);
    }

    /** The top bar's Switch role: today's role ends here and the picker opens; still signed in. */
    public function switch(Request $request)
    {
        StaffRoles::end($request->user(), $request);

        return redirect()->route('choose-role');
    }

    public function store(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'role' => ['required', 'string', Rule::in($user->allowedRoles())],
            'password' => ['nullable', 'string'],
        ], [
            'role.in' => 'That role is not one of yours. Ask the director if it should be.',
        ]);

        // Director is the admin's whole app: the password again, every time.
        if ($data['role'] === 'director' && ! Hash::check((string) ($data['password'] ?? ''), $user->password)) {
            AuditTrail::record('director_refused', $user->name.' picked Director but the password was wrong', $user, $user->name, [], $user);

            throw ValidationException::withMessages(['password' => 'That password is not right. Director needs your password again.']);
        }

        StaffRoles::start($user, $data['role'], $request);

        return redirect()->route(StaffRoles::home($data['role']))
            ->with('success', 'Working as '.StaffRoles::label($data['role']).' today.');
    }
}
