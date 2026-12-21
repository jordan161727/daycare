<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Choosing your own password — the first thing a new staff member does, and
 * the only screen they can reach until they have.
 */
class PasswordController extends Controller
{
    public function edit(Request $request)
    {
        return view('auth.change-password', [
            'forced' => $request->user()->mustChangePassword(),
        ]);
    }

    public function update(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => \App\Support\NewPassword::rules($user),
        ], \App\Support\NewPassword::messages());

        if (! Hash::check($validated['current_password'], $user->password)) {
            return back()->withErrors(['current_password' => 'That is not your current password.']);
        }

        $user->forceFill([
            'password' => $validated['password'],
            'must_change_password' => false,
            'temp_password_expires_at' => null,
            'password_changed_at' => now(),
        ])->save();

        // The password that opened this session is now in somebody's inbox, so
        // the session id it produced does not get to outlive it.
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('success', 'Your password has been updated.');
    }
}
