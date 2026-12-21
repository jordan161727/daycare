<?php

namespace App\Console\Commands;

use App\Services\StaffNotices;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * The bell's morning notices (App\Services\StaffNotices): children's
 * birthdays and what is on the calendar today. In the app only; nothing is
 * texted or emailed. Running it twice on the same day writes nothing new.
 */
class MorningNotices extends Command
{
    protected $signature = 'notices:morning {--date= : The morning to run for, Y-m-d (default today)}';

    protected $aliases = ['birthdays:notify'];

    protected $description = "Ring the staff bell with today's birthdays and calendar events";

    public function handle(StaffNotices $notices): int
    {
        $day = $this->option('date') ? Carbon::parse($this->option('date')) : Carbon::today();
        $written = $notices->morning($day);
        $this->info($written.' '.($written === 1 ? 'notice' : 'notices').' for '.$day->toDateString().'.');

        return self::SUCCESS;
    }
}
