<?php

namespace App\Services;

use App\Models\Child;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Inviting parents to the app (24 Nov 2026).
 *
 * The first time a parent with Texts ticked is sent a message, they are
 * also texted an invite of their own: a link to /invite/<token>, good for 48
 * hours. That happens once — the parent is "invited" from then on, and any
 * further invite is an administrator's resend. A parent already on the app
 * is never invited again.
 *
 * The raw token exists only in the text that carries it. The database keeps
 * its SHA-256 (ParentInvite::hashToken) and the log a masked copy.
 *
 * validateInviteToken() is the one check of a link, for the /invite page now
 * and the app's API later. Seeing the page never uses a link: it is used when
 * the parent signs in to the app (activate()).
 */
class ParentOnboarding
{
    public function __construct(private Texter $texter) {}

    /**
     * After a message reached these recipients of one child's family: invite
     * every one of them who has never been invited and is not on the app.
     *
     * @param  list<array{person_id: int}>  $gets  Messaging::recipientsFor()['gets']
     * @return int invites sent
     */
    public function inviteNewRecipients(Child $child, array $gets, ?User $by): int
    {
        $sent = 0;

        // Only the child's App parent is invited (one parent a child uses the
        // app, 24 Nov 2026); the others keep getting texts as before.
        $appParent = AppParent::of(AppParent::linksOf($child->id))['link']?->person_id;
        $people = Person::whereIn('id', array_column($gets, 'person_id'))->whereKey($appParent ?? 0)->get();

        foreach ($people as $person) {
            if ($person->app_status !== Person::APP_NOT_INVITED || $person->app_activated_at !== null) {
                continue;
            }

            if (Person::e164($person->cell) === null) {
                continue;
            }

            $this->sendInvite($child, $person, $by, resend: false, withMessage: true);
            $sent++;
        }

        return $sent;
    }

    /**
     * Text an invite: a new link, and any link before it for this child and
     * parent stops working. A resend is refused past three a day.
     *
     * @return array{invite: ParentInvite, sent: bool}
     *
     * @throws \DomainException when the resend limit is reached or the number is unusable
     */
    public function sendInvite(Child $child, Person $person, ?User $by, bool $resend = true, bool $withMessage = false): array
    {
        $phone = Person::e164($person->cell);

        if ($phone === null) {
            throw new \DomainException($person->name.' has no mobile number the invite can go to.');
        }

        if ($resend && $this->resendsToday($child, $person) >= ParentInvite::RESENDS_PER_DAY) {
            throw new \DomainException('Limit reached — try again tomorrow.');
        }

        $raw = self::newToken();

        $invite = DB::transaction(function () use ($child, $person, $by, $phone, $raw, $resend) {
            // Texted links only: a code the office handed over keeps working
            // (InvitationService makes and stops those).
            $previous = ParentInvite::where('child_id', $child->id)->where('person_id', $person->id)->texts()->open()->get();
            foreach ($previous as $old) {
                $old->forceFill(['cancelled_at' => now()])->save();
            }

            $invite = ParentInvite::create([
                'child_id' => $child->id,
                'person_id' => $person->id,
                'phone' => $phone,
                'token_hash' => ParentInvite::hashToken($raw),
                'expires_at' => now()->addHours(ParentInvite::LIFETIME_HOURS),
                'created_by' => $by?->id,
                'resend_count' => $resend ? $this->resendsToday($child, $person) + 1 : 0,
            ]);

            if ($person->app_status !== Person::APP_ACTIVE && $person->app_activated_at === null) {
                $person->forceFill(['app_status' => Person::APP_INVITED])->save();
            }

            return $invite;
        });

        $sent = $this->texter->sendSecret(
            Texter::e164(config('daycare.messages.office_line')) ?? (string) config('daycare.messages.office_line'),
            $phone,
            $this->inviteText($child, $raw),
            $this->inviteText($child, self::mask($raw)),
        );

        AuditTrail::record(
            $resend ? 'invite_resent' : 'invite_sent',
            ($resend ? 'Resent the app invite to ' : 'Sent the app invite to ').$person->name.' for '.$child->first_name.' '.$child->last_name
                .($withMessage ? ' (with their first message)' : ''),
            $child,
            $child->first_name.' '.$child->last_name,
            ['child_id' => $child->id, 'person_id' => $person->id, 'invite_id' => $invite->id, 'resend' => $resend, 'phone_last4' => substr($phone, -4), 'texted' => $sent],
            $by,
        );

        return ['invite' => $invite, 'sent' => $sent];
    }

    /** Resends for this child and parent since midnight on the centre's clock. */
    public function resendsToday(Child $child, Person $person): int
    {
        $midnight = Carbon::now(config('app.timezone'))->startOfDay();

        return ParentInvite::where('child_id', $child->id)
            ->where('person_id', $person->id)
            ->texts()
            ->where('resend_count', '>', 0)
            ->where('created_at', '>=', $midnight->copy()->utc())
            ->count();
    }

    /**
     * What a link is: valid, expired, used, cancelled or not_found — with the
     * invite when there is one. Reading it changes nothing.
     *
     * @return array{status: string, invite: ?ParentInvite}
     */
    public function validateInviteToken(string $rawToken): array
    {
        // A code's link opens /join, not this page.
        $invite = $rawToken === '' ? null : ParentInvite::with(['child', 'person'])->texts()
            ->where('token_hash', ParentInvite::hashToken($rawToken))
            ->first();

        return [
            'status' => $invite ? $invite->state() : ParentInvite::NOT_FOUND,
            'invite' => $invite,
        ];
    }

    /**
     * The parent signed in to the app: they are Active, and every live link
     * they were sent is used.
     */
    public function activate(Person $person): void
    {
        DB::transaction(function () use ($person) {
            ParentInvite::where('person_id', $person->id)->open()
                ->where('expires_at', '>', now())
                ->update(['used_at' => now()]);

            $person->forceFill([
                'app_status' => Person::APP_ACTIVE,
                'app_activated_at' => $person->app_activated_at ?? now(),
            ])->save();
        });
    }

    /** The text itself, word for word. */
    public function inviteText(Child $child, string $token): string
    {
        return "You've been invited to follow {$child->first_name} at ".config('daycare.company.name').".\n"
            .'Open: '.self::inviteUrl($token).' (expires in '.ParentInvite::LIFETIME_HOURS.' hours)';
    }

    public static function inviteUrl(string $token): string
    {
        $base = rtrim((string) (config('daycare.parent_app.public_url') ?: config('app.url')), '/');

        return $base.'/invite/'.$token;
    }

    /** 32 random bytes, URL-safe: 43 characters. */
    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** A token as the log may show it: the first four characters. */
    public static function mask(string $token): string
    {
        return Str::substr($token, 0, 4).'…';
    }
}
