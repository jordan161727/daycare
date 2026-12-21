<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Concerns\AsPivot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One adult, one child, and what the first is for the second.
 *
 * A pivot with a model of its own because the flags on it are read on their
 * own terms — the pick-up list and the emergency list are queries against this
 * table, not a walk through everybody's links.
 */
class ChildPerson extends Model
{
    use AsPivot;

    protected $table = 'child_people';

    protected $fillable = [
        'child_id', 'person_id', 'relationship',
        'is_guardian', 'can_pickup', 'pickup_days', 'is_emergency',
        'pays_fees', 'gets_texts',
        'priority', 'restriction', 'source',
        // Parent onboarding (24 Nov 2026): the one to call first, whether the
        // parent app shows this child, and the office's custody notes.
        'is_primary', 'can_view_in_app', 'custody_notes',
        // Set through App\Services\AppParent, which keeps it to one a child.
        'is_app_parent',
    ];

    protected $casts = [
        // The one parent who uses the app for this child (App\Services\AppParent).
        'is_app_parent' => 'boolean',
        'is_primary' => 'boolean',
        'can_view_in_app' => 'boolean',
        'is_guardian' => 'boolean',
        'can_pickup' => 'boolean',
        'is_emergency' => 'boolean',
        'pays_fees' => 'boolean',
        'gets_texts' => 'boolean',
        'priority' => 'integer',
    ];

    /**
     * A new guardian with a mobile gets the texts unless somebody said
     * otherwise (QA #45, 12 Nov 2026). Saved off by default, every family
     * added since the column arrived was out of reach and Messages went to
     * nobody. A link written with gets_texts said either way keeps it; STOP,
     * a restriction and the untick on the record still win, as before.
     */
    protected static function booted(): void
    {
        // Texts, a restriction, a new link: the Parent app badge recounts.
        static::saved(fn () => \App\Services\ParentAppRoster::forgetBadge());
        static::deleted(fn () => \App\Services\ParentAppRoster::forgetBadge());

        static::creating(function (self $link) {
            if (array_key_exists('gets_texts', $link->getAttributes())) {
                return;
            }
            $cell = $link->person_id ? Person::whereKey($link->person_id)->value('cell') : null;
            $link->gets_texts = (bool) $link->is_guardian && Person::e164($cell) !== null;
        });
    }

    public function child(): BelongsTo
    {
        return $this->belongsTo(Child::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /**
     * Whether this person may actually collect this child today.
     *
     * The tick alone is not the answer. A restriction — a court order, most
     * often — overrides it, so that a tick left on by mistake cannot readmit
     * somebody who has been excluded. Anywhere that asks "may they collect"
     * asks here rather than reading can_pickup.
     */
    public function allowsPickup(): bool
    {
        return $this->can_pickup && blank($this->restriction) && $this->collectsToday();
    }

    /**
     * Whether today is one of their pick-up days. No days set is every day;
     * "Mon,Thu" is grandma on Mondays and Thursdays and nobody else's.
     */
    public function collectsToday(): bool
    {
        if (blank($this->pickup_days)) {
            return true;
        }

        return in_array(today()->format('D'), array_map('trim', explode(',', (string) $this->pickup_days)), true);
    }

    /** The pick-up list, as a scope so the rule is written once. */
    public function scopeAllowedToCollect($query)
    {
        return $query->where('can_pickup', true)->whereNull('restriction')
            ->where(fn ($days) => $days->whereNull('pickup_days')
                ->orWhere('pickup_days', '')
                ->orWhere('pickup_days', 'like', '%'.today()->format('D').'%'));
    }

    /**
     * The emergency list, in the order the centre rings them. A restricted
     * person is left off whatever the tick says: nobody rings the parent a
     * court order keeps away to say the child is hurt.
     */
    public function scopeEmergencyOrder($query)
    {
        return $query->where('is_emergency', true)->whereNull('restriction')->orderBy('priority');
    }
}
