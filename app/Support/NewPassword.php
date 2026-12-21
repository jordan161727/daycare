<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * The one rule for a new staff password (forgot-password round, Dec 2026):
 * every form that sets one — the emailed reset link, Profile > Change
 * password, the forced change after a temporary password, Staff record >
 * Save password and Add/Edit teacher — asks for the same things and says
 * the same thing when one is missing.
 *
 * Length and character classes are Password::defaults() (AppServiceProvider);
 * this adds "typed twice" and "not the password you already have".
 */
final class NewPassword
{
    /** Shown on the page before anybody presses Save. */
    public const HINTS = [
        'At least 12 characters',
        'At least one letter and one number',
        'Typed the same in both boxes',
        'Different from your current password',
    ];

    /**
     * @param  User|null  $for  whose password this replaces; null for a new account
     * @return array<int, mixed>
     */
    public static function rules(?User $for, bool $required = true): array
    {
        return [
            $required ? 'required' : 'nullable',
            'string',
            'max:200',
            Password::defaults(),
            'confirmed',
            function (string $attribute, mixed $value, Closure $fail) use ($for) {
                if ($for !== null && filled($for->password) && is_string($value) && Hash::check($value, $for->password)) {
                    $fail('Choose a password that’s different from your current one.');
                }
            },
        ];
    }

    /** @return array<string, string> one clear sentence per failure */
    public static function messages(string $field = 'password'): array
    {
        return [
            $field.'.required' => 'Type a new password.',
            $field.'.max' => 'Use at most 200 characters.',
            $field.'.min' => 'Use at least 12 characters.',
            $field.'.password.letters' => 'Include at least one letter.',
            $field.'.password.numbers' => 'Include at least one number.',
            $field.'.confirmed' => 'The two passwords don’t match. Type the same password in both boxes.',
        ];
    }
}
