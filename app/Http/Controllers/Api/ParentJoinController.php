<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ParentAccount;
use App\Models\ParentInvite;
use App\Services\InvitationService;
use App\Services\ParentPortal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Joining with an invite code inside the app (26 Nov 2026) — the /join web
 * pages as two JSON calls, ending signed in, so a new parent goes from the
 * code straight to their children:
 *
 *   POST /api/parent/join/check  {code}             → who the code is for
 *   POST /api/parent/join        {code, username, password, …} → a token
 *
 * The same InvitationService does the work, so the code's rules (expiry, one
 * use, ten wrong tries lock it) are the web's. Nothing about the child shows
 * before a code works — then only the first name and room.
 */
class ParentJoinController extends Controller
{
    /** Why a code didn't work, in the web page's words. */
    private const PROBLEMS = [
        ParentInvite::EXPIRED => 'This code has expired. Ask the front desk for a new one — it takes a minute.',
        ParentInvite::CANCELLED => 'This code no longer works. Ask the front desk for the latest one.',
        ParentInvite::USED => 'This code has already been used. If that was you, sign in with your username.',
        ParentInvite::LOCKED => 'This code is locked after too many wrong tries. Ask the front desk for a new one.',
        ParentInvite::NOT_FOUND => 'We couldn’t find that code. Check the letters and numbers on your slip.',
    ];

    public function __construct(private InvitationService $codes, private ParentPortal $portal) {}

    public function check(Request $request): JsonResponse
    {
        $invite = $this->valid($request->validate(['code' => ['required', 'string', 'max:40']])['code']);

        return response()->json([
            'grown_up' => Str::before((string) $invite->person->name, ' '),
            'child' => $invite->child->first_name,
            'room' => $invite->child->classroom === 'PreK' ? 'Pre-K' : $invite->child->classroom,
            // Already has a login (joined for another child): only their password is asked for.
            'existing_username' => $invite->person->parentAccount?->username,
        ]);
    }

    public function complete(Request $request): JsonResponse
    {
        $invite = $this->valid($request->validate(['code' => ['required', 'string', 'max:40']])['code']);
        $account = $invite->person->parentAccount;

        if ($account) {
            $data = $request->validate(['password' => ['required', 'string', 'max:200']]);
            if (! Hash::check($data['password'], $account->password)) {
                $invite->increment('attempts');
                throw ValidationException::withMessages(['password' => 'That password isn’t right. Use the one you set up before.']);
            }
        } else {
            $request->merge(['username' => ParentAccount::normalise((string) $request->input('username'))]);
            $data = $request->validate([
                'username' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[a-z0-9][a-z0-9._]*$/', Rule::unique('parent_accounts', 'username')],
                'email' => ['nullable', 'email', 'max:120'],
                'password' => ['required', 'confirmed', 'max:200', Password::min(8)->letters()->numbers()],
            ], [
                'username.regex' => 'Use letters, numbers, dots or underscores, starting with a letter or number.',
                'username.unique' => 'That username is taken. Try another.',
                'password.confirmed' => 'The two passwords don’t match.',
            ]);
        }

        try {
            $person = $this->codes->complete($invite, $data);
        } catch (\DomainException $e) {
            throw ValidationException::withMessages(['code' => self::PROBLEMS[$e->getMessage()] ?? self::PROBLEMS[ParentInvite::NOT_FOUND]]);
        }

        // They just chose their login: no separate profile step, straight to their children.
        $person->parentAccount()->whereNull('profile_done_at')->update(['profile_done_at' => now()]);

        return response()->json([
            'token' => $this->portal->issueToken($person, (string) $request->input('device_name', '')),
            'token_type' => 'Bearer',
            'expires_in_days' => (int) config('daycare.parent_app.token_days', 90),
            'parent' => app(ParentAppController::class)->profile($person),
        ], 201);
    }

    /** The invite a typed code stands for, or a 422 under "code" saying why not. */
    private function valid(string $typed): ParentInvite
    {
        [$state, $invite] = $this->codes->check($typed);

        if ($state !== ParentInvite::VALID || $invite === null) {
            throw ValidationException::withMessages(['code' => self::PROBLEMS[$state] ?? self::PROBLEMS[ParentInvite::NOT_FOUND]]);
        }

        return $invite->load(['child', 'person.parentAccount']);
    }
}
