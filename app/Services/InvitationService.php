<?php

namespace App\Services;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\ParentAccount;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Invite codes (25 Nov 2026, "Option C — admin-generated invitation").
 *
 * Next to the texted invite (ParentOnboarding), not instead of it: the office
 * makes a code and a link for a child's app grown-up and hands it over itself
 * — a message, in person, a printed slip. Nothing is texted, so a grown-up
 * with no usable cell number can join too. They type the code at /join,
 * choose a username and password, and sign in to the app with those.
 *
 * A code is a parent_invites row of kind 'code'. One child and grown-up have
 * at most one live code: a new one stops the one before. Codes work for
 * config('daycare.parent_app.invitation_expiry_days') days, and lock after
 * ParentInvite::MAX_ATTEMPTS wrong codes typed against their link.
 */
class InvitationService
{
    public function __construct(private ParentAppRoster $roster, private ParentOnboarding $onboarding) {}

    /**
     * A new code for this child's app grown-up; any live code for them stops.
     * A grown-up who isn't marked as the app grown-up yet (the only one who
     * could be, with a number to put right) is marked now — and on every
     * record the child is kept as.
     *
     * @throws \DomainException when the child has no app grown-up yet, or it isn't this person
     */
    public function generate(Child $child, Person $person, ?User $admin, bool $regenerate = false): ParentInvite
    {
        $row = ParentAppRoster::rowFor($this->roster->rows(), $child->id);

        if ($row === null || $row['child']['withdrawn']) {
            throw new \DomainException($child->first_name.' isn’t on the Family app list.');
        }
        if ($row['task'] === 'on') {
            throw new \DomainException($person->name.' already uses the app.');
        }
        if ($row['person_id'] !== $person->id) {
            throw new \DomainException('Pick '.$row['child']['first'].'’s app grown-up first, then make a code.');
        }

        $child = Child::find($row['child']['id']);
        $records = $row['child']['records'];
        $this->markAppParent($records, $person, $admin);

        $invite = DB::transaction(function () use ($child, $person, $admin, $records) {
            ParentInvite::codes()->open()->where('person_id', $person->id)->whereIn('child_id', $records)
                ->update(['cancelled_at' => now()]);

            [$code, $token] = [$this->newCode(), ParentOnboarding::newToken()];

            $invite = ParentInvite::create([
                'child_id' => $child->id,
                'person_id' => $person->id,
                'kind' => ParentInvite::KIND_CODE,
                'phone' => null,
                'token_hash' => ParentInvite::hashToken($token),
                'code_hash' => ParentInvite::hashCode($code),
                'code_secret' => $code,
                'token_secret' => $token,
                'expires_at' => now()->addDays(max(1, (int) config('daycare.parent_app.invitation_expiry_days', 14))),
                'created_by' => $admin?->id,
            ]);

            if ($person->app_status !== Person::APP_ACTIVE && $person->app_activated_at === null) {
                $person->forceFill(['app_status' => Person::APP_INVITED])->save();
            }

            return $invite;
        });

        ParentAppRoster::forgetBadge();
        AuditTrail::record(
            $regenerate ? 'invite_code_remade' : 'invite_code_made',
            ($regenerate ? 'Made a new invite code for ' : 'Made an invite code for ').$person->name.' for '.$child->first_name.' '.$child->last_name,
            $child,
            $child->first_name.' '.$child->last_name,
            ['child_id' => $child->id, 'person_id' => $person->id, 'invite_id' => $invite->id, 'records' => $records],
            $admin,
        );

        return $invite;
    }

    /** The same child and grown-up, a new code: the old one stops right away. */
    public function regenerate(ParentInvite $invite, ?User $admin): ParentInvite
    {
        return $this->generate($invite->child, $invite->person, $admin, regenerate: true);
    }

    public function revoke(ParentInvite $invite, ?User $admin): void
    {
        if ($invite->used_at === null && $invite->cancelled_at === null) {
            $invite->forceFill(['cancelled_at' => now()])->save();
        }
        ParentAppRoster::forgetBadge();

        AuditTrail::record(
            'invite_code_stopped',
            'Stopped the invite code for '.$invite->person->name.' for '.$invite->child->first_name.' '.$invite->child->last_name,
            $invite->child,
            $invite->child->first_name.' '.$invite->child->last_name,
            ['child_id' => $invite->child_id, 'person_id' => $invite->person_id, 'invite_id' => $invite->id],
            $admin,
        );
    }

    /**
     * What a typed code is: [state, invite]. A code typed against a code's
     * link that isn't that link's code counts as a wrong try on the link.
     *
     * @return array{0: string, 1: ?ParentInvite}
     */
    public function check(string $typed, ?string $token = null): array
    {
        $code = ParentInvite::normaliseCode($typed);
        $invite = $code === '' ? null : ParentInvite::codes()->where('code_hash', ParentInvite::hashCode($code))->first();
        $link = filled($token) ? $this->byToken((string) $token) : null;

        if ($link !== null && $invite === null) {
            $link->increment('attempts');

            return [$link->fresh()->state() === ParentInvite::LOCKED ? ParentInvite::LOCKED : ParentInvite::NOT_FOUND, null];
        }

        return $invite ? [$invite->state(), $invite] : [ParentInvite::NOT_FOUND, null];
    }

    /** The code row a /join/<token> link stands for. */
    public function byToken(string $token): ?ParentInvite
    {
        return $token === '' ? null : ParentInvite::codes()->where('token_hash', ParentInvite::hashToken($token))->first();
    }

    /**
     * Use a code: the grown-up gets a login (or keeps the one they have), is
     * the app grown-up on every record the child is kept as, and is on the app.
     *
     * @param  array{username?: string, password: string, email?: ?string}  $account
     *
     * @throws \DomainException with the code's state when it no longer works
     */
    public function complete(ParentInvite $invite, array $account): Person
    {
        $person = DB::transaction(function () use ($invite, $account) {
            $invite = ParentInvite::whereKey($invite->id)->lockForUpdate()->firstOrFail();

            if (($state = $invite->state()) !== ParentInvite::VALID) {
                throw new \DomainException($state);
            }

            $person = $invite->person;
            if (! $person->parentAccount()->exists()) {
                $person->parentAccount()->create([
                    'username' => ParentAccount::normalise($account['username']),
                    'password' => $account['password'],
                    'email' => $account['email'] ?? null,
                ]);
            }

            $row = ParentAppRoster::rowFor($this->roster->rows(), $invite->child_id);
            $this->markAppParent($row['child']['records'] ?? [$invite->child_id], $person, null);

            $invite->forceFill(['used_at' => now()])->save();

            return $person;
        });

        $this->onboarding->activate($person);
        ParentAppRoster::forgetBadge();

        AuditTrail::record(
            'invite_code_used',
            $person->name.' joined the app with an invite code for '.$invite->child->first_name.' '.$invite->child->last_name,
            $invite->child,
            $invite->child->first_name.' '.$invite->child->last_name,
            ['child_id' => $invite->child_id, 'person_id' => $person->id, 'invite_id' => $invite->id],
        );

        return $person;
    }

    /**
     * Check and use in one go (for callers without the two-step /join form).
     *
     * @throws \DomainException with the code's state when it doesn't work
     */
    public function redeem(string $codeOrToken, array $account): Person
    {
        [$state, $invite] = $this->check($codeOrToken);
        $invite ??= $this->byToken(trim($codeOrToken));
        $state = $invite?->state() ?? $state;

        if ($invite === null || $state !== ParentInvite::VALID) {
            throw new \DomainException($invite ? $state : ParentInvite::NOT_FOUND);
        }

        return $this->complete($invite, $account);
    }

    /** Where codes are typed in: https://…/join. */
    public static function joinBase(): string
    {
        return rtrim((string) (config('daycare.parent_app.public_url') ?: config('app.url')), '/').'/join';
    }

    /** A code's link — the code fills itself in. */
    public static function link(ParentInvite $invite): string
    {
        return self::joinBase().'/'.$invite->token_secret;
    }

    /**
     * Mark the grown-up the app grown-up on each record — skipping a record
     * they're not on, or restricted on.
     */
    private function markAppParent(array $records, Person $person, ?User $by): void
    {
        foreach (Child::whereIn('id', $records)->get() as $record) {
            $link = ChildPerson::where('child_id', $record->id)->where('person_id', $person->id)->first();
            if ($link === null || ($link->is_app_parent && $link->gets_texts)) {
                continue;
            }
            try {
                AppParent::set($record, $person, $by);
            } catch (\DomainException) {
                // Restricted on that record: leave it as it is.
            }
        }
    }

    private function newCode(): string
    {
        $alphabet = ParentInvite::CODE_ALPHABET;

        for ($try = 0; $try < 20; $try++) {
            $code = '';
            for ($i = 0; $i < ParentInvite::CODE_LENGTH; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            if (! ParentInvite::where('code_hash', ParentInvite::hashCode($code))->exists()) {
                return $code;
            }
        }

        throw new \RuntimeException('Could not make a unique invite code.');
    }
}
