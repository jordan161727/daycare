<?php

namespace App\Console\Commands;

use App\Models\BillingAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Post each family billing account's charge for the week: the parent share on
 * DSS + parent share, the tuition on private pay, nothing on plain DSS. Runs
 * Monday mornings (routes/console.php). Safe to run again — an account gets
 * one charge per week.
 */
class PostWeeklyCharges extends Command
{
    protected $signature = 'billing:post-weekly-charges {--week= : Any date in the week to charge (defaults to this week)}';

    protected $description = 'Post this week\'s charge on every family billing account that owes something';

    public function handle(): int
    {
        try {
            $day = $this->option('week') ? Carbon::parse($this->option('week')) : Carbon::today();
        } catch (\Throwable) {
            $this->error('Could not read the date '.$this->option('week').'.');

            return self::FAILURE;
        }

        $posted = 0;
        $total = 0.0;
        BillingAccount::query()->orderBy('number')->each(function (BillingAccount $account) use ($day, &$posted, &$total) {
            if ($charge = $account->postWeeklyCharge($day)) {
                $posted++;
                $total += (float) $charge->amount;
            }
        });

        $monday = $day->copy()->startOfWeek(Carbon::MONDAY);
        $this->info($posted.' charge'.($posted === 1 ? '' : 's').' posted for the week of '.$monday->format('M j, Y').' ($'.number_format($total, 2).').');

        return self::SUCCESS;
    }
}
