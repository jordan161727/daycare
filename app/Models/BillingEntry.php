<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line on a family billing account: a weekly charge, or a payment the
 * office recorded. The amount is always positive; the kind says which way.
 */
class BillingEntry extends Model
{
    public const CHARGE = 'charge';

    public const PAYMENT = 'payment';

    /** How a payment came in, as the office records it. */
    public const METHODS = ['Clover card', 'Clover cash', 'Cash', 'Check', 'Other'];

    protected $fillable = ['billing_account_id', 'kind', 'amount', 'posted_on', 'week_of', 'method', 'note', 'created_by'];

    protected $casts = [
        'amount' => 'decimal:2',
        'posted_on' => 'date:Y-m-d',
        'week_of' => 'date:Y-m-d',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(BillingAccount::class, 'billing_account_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isPayment(): bool
    {
        return $this->kind === self::PAYMENT;
    }

    /**
     * "Weekly charges · week of Nov 16", or as the account sheet has them:
     * "Payment · Clover · card ending 4417", "Payment · Clover · cash",
     * "Payment · Check · #1022".
     */
    public function description(): string
    {
        if (! $this->isPayment()) {
            // Who it was for (the note) shows on hover, not in the line.
            return 'Weekly charges'.($this->week_of ? ' · week of '.$this->week_of->format('M j') : '');
        }

        [$via, $how] = match ($this->method) {
            'Clover card' => ['Clover', $this->note ? null : 'card'],
            'Clover cash' => ['Clover', 'cash'],
            default => [$this->method, null],
        };

        return collect(['Payment', $via, $how, $this->note])->filter()->implode(' · ');
    }
}
