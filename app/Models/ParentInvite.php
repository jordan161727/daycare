<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One invitation for one parent to follow one child in the app: a texted
 * link (kind 'text'), or since 25 Nov 2026 an invite code the office hands
 * over itself (kind 'code').
 *
 * A texted link keeps only token_hash — hash('sha256', $rawToken) — and the
 * raw token never comes back out of this table and must never be logged.
 * A code keeps the HMAC of the code (code_hash) to find its row, and the code
 * and its link's token encrypted (code_secret, token_secret) so "Show code"
 * can show them again. Issuing and checking texted links live in
 * App\Services\ParentOnboarding, codes in App\Services\InvitationService.
 */
class ParentInvite extends Model
{
    /** A texted link works this long. */
    public const LIFETIME_HOURS = 48;

    /** Resends a child and parent a day, on the centre's clock. */
    public const RESENDS_PER_DAY = 3;

    /** Wrong codes typed against one code's link before it locks. */
    public const MAX_ATTEMPTS = 10;

    public const KIND_TEXT = 'text';

    public const KIND_CODE = 'code';

    /** Letters and digits a code is made of: no 0 O 1 I L to misread. */
    public const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const CODE_LENGTH = 8;

    public const VALID = 'valid';

    public const EXPIRED = 'expired';

    public const USED = 'used';

    public const CANCELLED = 'cancelled';

    public const LOCKED = 'locked';

    public const NOT_FOUND = 'not_found';

    protected $fillable = [
        'child_id', 'person_id', 'kind', 'phone', 'token_hash', 'code_hash', 'code_secret', 'token_secret',
        'expires_at', 'used_at', 'cancelled_at', 'created_by', 'resend_count', 'attempts',
    ];

    protected $hidden = ['token_hash', 'code_hash', 'code_secret', 'token_secret'];

    protected $attributes = ['kind' => self::KIND_TEXT];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'resend_count' => 'integer',
        'attempts' => 'integer',
        'code_secret' => 'encrypted',
        'token_secret' => 'encrypted',
    ];

    public static function hashToken(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    /** What a typed code is looked up by: keyed, so the table alone can't be tried offline. */
    public static function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    /**
     * A code as typed — any case, with or without the dash or spaces — as
     * stored: eight capitals, or '' when it can't be one.
     */
    public static function normaliseCode(string $typed): string
    {
        $code = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($typed));

        return strlen($code) === self::CODE_LENGTH && strspn($code, self::CODE_ALPHABET) === self::CODE_LENGTH ? $code : '';
    }

    /** "K7QM3XPA" as people read it: "K7QM-3XPA". */
    public static function formatCode(string $code): string
    {
        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    public function child(): BelongsTo
    {
        return $this->belongsTo(Child::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Not used and not cancelled — still a live link until it expires. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('used_at')->whereNull('cancelled_at');
    }

    public function scopeCodes(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_CODE);
    }

    public function scopeTexts(Builder $query): Builder
    {
        return $query->where('kind', self::KIND_TEXT);
    }

    /** Codes that still let a parent in. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->open()->where('expires_at', '>', now())->where('attempts', '<', self::MAX_ATTEMPTS);
    }

    public function scopeExpired(Builder $query): Builder
    {
        return $query->open()->where('expires_at', '<=', now());
    }

    public function scopeRedeemed(Builder $query): Builder
    {
        return $query->whereNotNull('used_at');
    }

    /**
     * What a link or code is now: used and cancelled first, whatever the
     * clock says, then locked after ten wrong codes, then expired.
     */
    public function state(?Carbon $now = null): string
    {
        return match (true) {
            $this->used_at !== null => self::USED,
            $this->cancelled_at !== null => self::CANCELLED,
            $this->attempts >= self::MAX_ATTEMPTS => self::LOCKED,
            $this->expires_at->lte($now ?? now()) => self::EXPIRED,
            default => self::VALID,
        };
    }

    /** The words the Family app page uses: active | expired | redeemed | revoked | locked. */
    protected function status(): Attribute
    {
        return Attribute::get(fn () => [
            self::VALID => 'active',
            self::EXPIRED => 'expired',
            self::USED => 'redeemed',
            self::CANCELLED => 'revoked',
            self::LOCKED => 'locked',
        ][$this->state()]);
    }

    protected function formattedCode(): Attribute
    {
        return Attribute::get(fn () => $this->code_secret ? self::formatCode($this->code_secret) : null);
    }

    public function isCode(): bool
    {
        return $this->kind === self::KIND_CODE;
    }
}
