<?php

namespace App\Http\Controllers;

use App\Models\ParentAccount;
use App\Models\ParentInvite;
use App\Services\InvitationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * /join (25 Nov 2026): where a parent types the invite code the front desk
 * gave them, then chooses the username and password they'll sign in to the
 * AngelNest app with. Public, and limited per address (AppServiceProvider's
 * "join" limiters); ten wrong codes against one code's link lock it.
 *
 * Nothing about the child shows before a code works — then only the child's
 * first name and room. There is no parent web app to land in: the last page
 * says which username to use in the app, and links to the stores.
 */
class JoinController extends Controller
{
    private const SESSION = 'join.invite';

    public function __construct(private InvitationService $codes) {}

    /** The enter-code form; /join/<token> fills the code in. */
    public function form(Request $request, ?string $token = null)
    {
        $code = old('code', '');
        $error = session('join_error');

        if ($token !== null && $code === '' && $error === null) {
            $invite = $this->codes->byToken($token);
            $state = $invite?->state() ?? ParentInvite::NOT_FOUND;
            $state === ParentInvite::VALID ? $code = $invite->formatted_code : $error = $state;
        }

        return $this->page('join.code', ['code' => $code, 'token' => $token, 'error' => $error]);
    }

    /** A code typed in: on to the account step, or back with why not. */
    public function check(Request $request)
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:40'],
            'token' => ['nullable', 'string', 'max:100'],
        ]);

        [$state, $invite] = $this->codes->check((string) ($data['code'] ?? ''), $data['token'] ?? null);

        if ($state !== ParentInvite::VALID) {
            return redirect()->to($this->back($data['token'] ?? null))
                ->withInput(['code' => $data['code'] ?? ''])
                ->with('join_error', $state);
        }

        $request->session()->put(self::SESSION, $invite->id);

        return redirect()->route('join.account');
    }

    /** Set up the login: a username and password, or the password they already have. */
    public function account(Request $request)
    {
        $invite = $this->current($request);
        if (! $invite instanceof ParentInvite) {
            return $invite;
        }

        return $this->page('join.account', [
            'grownUp' => Str::before((string) $invite->person->name, ' '),
            'child' => $invite->child->first_name,
            'room' => $invite->child->classroom === 'PreK' ? 'Pre-K' : $invite->child->classroom,
            'existing' => $invite->person->parentAccount?->username,
        ]);
    }

    /** Use the code: the login is made, the grown-up is on the app. */
    public function complete(Request $request)
    {
        $invite = $this->current($request);
        if (! $invite instanceof ParentInvite) {
            return $invite;
        }

        $account = $invite->person->parentAccount;

        if ($account) {
            $data = $request->validate(['password' => ['required', 'string', 'max:200']]);
            if (! Hash::check($data['password'], $account->password)) {
                $invite->increment('attempts');

                return back()->withErrors(['password' => 'That password isn’t right. Use the one you set up before.']);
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
            $request->session()->forget(self::SESSION);

            return redirect()->route('join.form')->with('join_error', $e->getMessage());
        }

        $request->session()->forget(self::SESSION);
        $request->session()->regenerateToken();

        return redirect()->route('join.done')->with('joined', [
            'grownUp' => Str::before((string) $person->name, ' '),
            'child' => $invite->child->first_name,
            'username' => $person->parentAccount()->value('username'),
        ]);
    }

    public function done(Request $request)
    {
        $joined = session('joined');
        if (! is_array($joined)) {
            return redirect()->route('join.form');
        }

        return $this->page('join.done', $joined + [
            'appStore' => config('daycare.parent_app.app_store_url'),
            'playStore' => config('daycare.parent_app.play_store_url'),
        ]);
    }

    /** The code checked earlier in this browser, if it still works. */
    private function current(Request $request): ParentInvite|\Illuminate\Http\RedirectResponse
    {
        $invite = ParentInvite::codes()->with(['child', 'person.parentAccount'])->find($request->session()->get(self::SESSION));

        if ($invite === null) {
            return redirect()->route('join.form');
        }
        if (($state = $invite->state()) !== ParentInvite::VALID) {
            $request->session()->forget(self::SESSION);

            return redirect()->route('join.form')->with('join_error', $state);
        }

        return $invite;
    }

    private function back(?string $token): string
    {
        return filled($token) && preg_match('/^[A-Za-z0-9_-]{20,100}$/', $token)
            ? route('join.token', ['token' => $token])
            : route('join.form');
    }

    private function page(string $view, array $data)
    {
        return response()->view($view, $data + ['app' => config('daycare.parent_app.name')])
            // A code page is never kept by a cache or a shared browser.
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
