<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt to identify yourself, however it was made.
 *
 * Two different acts share this table, and they are labelled apart rather than
 * merged: signing in at the browser, which opens the app, and presenting a
 * card or PIN at the kiosk, which does not. Somebody at the kiosk is not
 * logged in to anything — they are naming themselves to a clock — but from the
 * director's side both answer the same question, which is who identified
 * themselves as whom, from where, and when it failed.
 *
 * What is never recorded is the secret: no password, no PIN, no card code, in
 * any form, successful or not.
 *
 * Written once and never edited — like a punch, and for the same reason: the
 * value of this record is that it can be shown to somebody who was not there,
 * and a row somebody can change is not evidence of anything.
 */
class LoginEvent extends Model
{
    /* ---- the browser sign-in form ---- */

    public const SUCCESS = 'success';

    public const FAILED = 'failed';

    public const LOGOUT = 'logout';

    /* ---- the kiosk ---- */

    /** A card or PIN the clock recognised. Not a login. */
    /** The sign-in form or Forgot password refused to check: too many tries (B-31). */
    public const BLOCKED = 'blocked';

    public const KIOSK = 'kiosk';

    /** A card or PIN it did not, or one belonging to a locked-out account. */
    public const KIOSK_FAILED = 'kiosk_failed';

    /**
     * A card or PIN keyed at a kiosk that had had too many wrong ones, and so
     * was not checked at all (KioskGuessLimit). No user_id: it was never
     * looked up.
     */
    public const KIOSK_BLOCKED = 'kiosk_blocked';

    /**
     * A right card or PIN belonging to somebody who may not clock in — set to
     * Inactive on their staff profile, or not a staff account at all (QA
     * B-26, 16 Dec 2026). Refused, and written down with who it was.
     */
    public const KIOSK_INACTIVE = 'kiosk_inactive';

    /*
     * A room tablet re-paired to a room at its gear (QA K4, 16 Nov 2026).
     * user_id is the administrator whose PIN opened the gear; method says
     * what was keyed, "pin" for that PIN and "room_code" for the code.
     */
    public const TABLET_PAIRED = 'tablet_paired';

    /** An administrator PIN or a room code at the gear that did not work. */
    public const TABLET_PAIR_FAILED = 'tablet_pair_failed';

    /* ---- done to the account by somebody else ---- */

    /**
     * A director emailed this account a new temporary password. Not an
     * attempt to sign in, but it belongs beside them: it is why the next one
     * comes from a password the holder did not choose. by_user_id says who.
     */
    public const TEMP_PASSWORD = 'temp_password';

    /**
     * Somebody asked Forgot password? for this address. Written for every
     * ask, known address or not, with the address as typed; never the link.
     */
    public const RESET_REQUESTED = 'reset_requested';

    /** The holder chose a new password from a Forgot password? email link. */
    public const PASSWORD_RESET = 'password_reset';

    /** A director typed a new password on the staff profile. by_user_id says who. */
    public const PASSWORD_SET = 'password_set';

    /* ---- admin access given or taken away (B-34 follow-up, Dec 2026) ---- */
    public const ADMIN_GRANTED = 'admin_granted';

    public const ADMIN_REMOVED = 'admin_removed';

    /** One person's permissions changed on their Access tab (Dec 2026). */
    public const PERMISSIONS_CHANGED = 'permissions_changed';

    public const ACCESS_CHANGES = [self::ADMIN_GRANTED, self::ADMIN_REMOVED, self::PERMISSIONS_CHANGED];

    /** Only created_at. There is no such thing as updating one of these. */
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'by_user_id', 'email', 'outcome', 'method', 'detail', 'ip_address', 'user_agent'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Who did it, on a row the account holder did not. */
    public function by(): BelongsTo
    {
        return $this->belongsTo(User::class, 'by_user_id');
    }

    /** Everything that did not work, of either kind. */
    public function scopeFailures(Builder $query): Builder
    {
        return $query->whereIn('outcome', [self::FAILED, self::BLOCKED, self::KIOSK_FAILED, self::KIOSK_BLOCKED, self::KIOSK_INACTIVE, self::TABLET_PAIR_FAILED]);
    }

    public function failed(): bool
    {
        return in_array($this->outcome, [self::FAILED, self::BLOCKED, self::KIOSK_FAILED, self::KIOSK_BLOCKED, self::KIOSK_INACTIVE, self::TABLET_PAIR_FAILED], true);
    }

    /** What each outcome is called on screen. */
    public function label(): string
    {
        return match ($this->outcome) {
            self::SUCCESS => 'Signed in',
            self::FAILED => 'Sign-in failed',
            self::LOGOUT => 'Signed out',
            self::BLOCKED => 'Blocked: too many tries',
            self::KIOSK => 'Recognised at kiosk',
            self::KIOSK_FAILED => 'Not recognized at kiosk',
            self::KIOSK_BLOCKED => 'Blocked at kiosk: too many tries',
            self::KIOSK_INACTIVE => 'Refused at kiosk: not active',
            self::TABLET_PAIRED => 'Room tablet paired',
            self::TABLET_PAIR_FAILED => 'Room tablet pairing failed',
            self::TEMP_PASSWORD => 'Temporary password sent',
            self::RESET_REQUESTED => 'Password reset requested',
            self::PASSWORD_RESET => 'Password reset completed',
            self::PASSWORD_SET => 'Password set',
            self::ADMIN_GRANTED => 'Admin access given',
            self::ADMIN_REMOVED => 'Admin access removed',
            self::PERMISSIONS_CHANGED => 'Permissions changed',
            default => ucfirst((string) $this->outcome),
        };
    }

    /**
     * Where the attempt came from, in the words the director uses.
     *
     * "Password" rather than "web": what distinguishes these rows is the thing
     * presented, which is also what decides how worried a run of failures
     * should make somebody.
     */
    public function source(): string
    {
        return match ($this->method) {
            'card' => 'Card',
            'pin' => 'PIN',
            'room_code' => 'Room code',
            'email' => 'Emailed by '.($this->by?->name ?? 'a director'),
            'link' => 'Email link',
            'reset_request' => 'Forgot password',
            'director' => 'Set by '.($this->by?->name ?? 'a director'),
            'access' => 'Access · by '.($this->by?->name ?? 'a director'),
            default => 'Password',
        };
    }

    /** Whether this row came from the kiosk rather than the sign-in form. */
    public function fromKiosk(): bool
    {
        return in_array($this->outcome, [self::KIOSK, self::KIOSK_FAILED, self::KIOSK_BLOCKED, self::KIOSK_INACTIVE, self::TABLET_PAIRED, self::TABLET_PAIR_FAILED], true);
    }
}
