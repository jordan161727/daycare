<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A family's billing account: one number that brothers and sisters share, so
 * the office bills the family once. Its ledger (billing_entries) holds a
 * charge each Monday for what the family owes and the payments the office
 * records by hand.
 */
class BillingAccount extends Model
{
    /** The first number handed out; each new account takes the next one. */
    public const FIRST_NUMBER = 200001;

    protected $fillable = ['number', 'name'];

    public function children(): HasMany
    {
        return $this->hasMany(Child::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(BillingEntry::class);
    }

    /** The children billed each week: those on the account who are Active. */
    public function billedChildren(): Collection
    {
        return $this->children()->where('status', 'Active')->orderBy('first_name')->get();
    }

    /** What the family owes each week, all children together. */
    public function weeklyTotal(): float
    {
        return round($this->billedChildren()->sum(fn (Child $child) => $child->familyWeekly()), 2);
    }

    /** Charges less payments: above zero is owed, below zero is credit. */
    public function balance(): float
    {
        $sums = $this->entries()->selectRaw('kind, SUM(amount) as total')->groupBy('kind')->pluck('total', 'kind');

        return round((float) ($sums[BillingEntry::CHARGE] ?? 0) - (float) ($sums[BillingEntry::PAYMENT] ?? 0), 2);
    }

    public function lastPayment(): ?BillingEntry
    {
        return $this->entries()->where('kind', BillingEntry::PAYMENT)->orderByDesc('posted_on')->orderByDesc('id')->first();
    }

    /**
     * Post this week's charge — once per account per week, and only when the
     * family owes something. Returns the charge, or null when none was due or
     * it was already posted.
     */
    public function postWeeklyCharge(\Carbon\CarbonInterface $day): ?BillingEntry
    {
        $monday = $day->copy()->startOfWeek(\Carbon\CarbonInterface::MONDAY)->startOfDay();
        $paying = $this->billedChildren()->filter(fn (Child $c) => $c->familyWeekly() > 0);
        $total = round($paying->sum(fn (Child $c) => $c->familyWeekly()), 2);

        if ($total <= 0 || $this->entries()->where('kind', BillingEntry::CHARGE)->whereDate('week_of', $monday)->exists()) {
            return null;
        }

        try {
            return $this->entries()->create([
                'kind' => BillingEntry::CHARGE,
                'amount' => $total,
                'posted_on' => $monday->toDateString(),
                'week_of' => $monday->toDateString(),
                // With more than one child paying, say who the charge is for.
                'note' => $paying->count() > 1
                    ? $paying->map(fn (Child $c) => $c->first_name.' '.Child::money($c->familyWeekly()))->implode(', ')
                    : null,
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return null; // another run posted it a moment ago
        }
    }

    /** The number the next new account will get: shown on "Create account 200027". */
    public static function nextNumber(bool $lock = false): string
    {
        // Every number has six digits, so the highest string is the highest number.
        $query = static::query();
        $highest = (int) ($lock ? $query->lockForUpdate() : $query)->max('number');

        return (string) max(self::FIRST_NUMBER, $highest + 1);
    }

    /** Open a new account on the next free number. */
    public static function open(?string $name = null): self
    {
        return DB::transaction(fn () => static::create(['number' => static::nextNumber(true), 'name' => filled($name) ? trim($name) : null]));
    }

    /**
     * The line under a suggested account: "Ana Rivera already pays for Lucia
     * Rivera", or who is on it when nobody is ticked "Pays".
     */
    public function suggestionLine(): string
    {
        $names = $this->children()->orderBy('first_name')->get()->map(fn (Child $c) => $c->displayName());
        $payer = $this->payers()->first();

        return $payer
            ? $payer.' already pays for '.$names->join(', ', ' and ')
            : $names->join(', ', ' and ').' '.($names->count() === 1 ? 'is' : 'are').' on it';
    }

    /** "Rivera family" when no name was given: from the first child's last name. */
    public function label(): string
    {
        if (filled($this->name)) {
            return $this->name;
        }
        $last = $this->children()->orderBy('id')->value('last_name');

        return $last ? $last.' family' : 'Family account';
    }

    /** Who pays on this account: everyone ticked "Pays" on any of its children, never a restricted person. */
    public function payers(): Collection
    {
        return $this->payerPeople()->pluck('name')->values();
    }

    /** The same payers as people, for the account sheet (name and email). */
    public function payerPeople(): Collection
    {
        return ChildPerson::query()
            ->whereIn('child_id', $this->children()->pluck('id'))
            ->where('pays_fees', true)
            ->where(fn ($q) => $q->whereNull('restriction')->orWhere('restriction', ''))
            ->with('person:id,name,email')
            ->get()
            ->map(fn ($link) => $link->person)
            ->filter(fn ($person) => $person && filled($person->name))
            ->unique('id')
            ->values();
    }
}
