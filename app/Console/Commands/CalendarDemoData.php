<?php

namespace App\Console\Commands;

use App\Models\CalendarEvent;
use App\Models\ClosureDay;
use App\Models\HolidayRule;
use App\Models\ScheduleWeek;
use App\Models\User;
use App\Services\HolidayCalendar;
use App\Services\WeekSchedule;
use Illuminate\Console\Command;

/**
 * Sample entries for the Calendar page, Holidays & Closures and the parent
 * app's calendar.
 *
 * Not for production. It writes:
 *  - the usual US holidays as yearly rules, written out years ahead as closed
 *    days exactly as the Holidays page does it (a weekend one is observed on
 *    the Friday or Monday), so the attendance and staff schedules follow;
 *  - two one-off closures (staff training days);
 *  - early closes and events from December 2026 to February 2027, all for
 *    the whole centre, one over several days.
 * Nothing is sent to families. A holiday or closed day already there is left
 * alone and not counted as its own.
 *
 * --undo takes away exactly what it wrote: the rules carrying its key (and
 * their future closed days), the one-off closures with its reasons, and the
 * events by title and date. Days it opens again get their schedules back.
 */
class CalendarDemoData extends Command
{
    protected $signature = 'demo:calendar
        {--undo : Remove the sample entries this wrote, and nothing else}
        {--force : Skip the "running as production" question — for a local box whose .env says production}';

    protected $description = 'Add (or remove) sample holidays, closures, early closes and events';

    public const KEY = 'demo-calendar:';

    /** [key, reason, type, month, day, weekday (ISO), nth (-1 = last)] */
    public const HOLIDAYS = [
        ['new-year', "New Year's Day", HolidayRule::FIXED, 1, 1, null, null],
        ['mlk', 'Martin Luther King Jr. Day', HolidayRule::NTH_WEEKDAY, 1, null, 1, 3],
        ['presidents', "Presidents' Day", HolidayRule::NTH_WEEKDAY, 2, null, 1, 3],
        ['memorial', 'Memorial Day', HolidayRule::NTH_WEEKDAY, 5, null, 1, -1],
        ['independence', 'Independence Day', HolidayRule::FIXED, 7, 4, null, null],
        ['labor', 'Labor Day', HolidayRule::NTH_WEEKDAY, 9, null, 1, 1],
        ['thanksgiving', 'Thanksgiving', HolidayRule::NTH_WEEKDAY, 11, null, 4, 4],
        ['christmas', 'Christmas Day', HolidayRule::FIXED, 12, 25, null, null],
    ];

    /** [date, reason]: one-off closed days. */
    public const CLOSED = [
        ['2027-01-29', 'Staff training day'],
        ['2027-02-26', 'Staff training day'],
    ];

    /** [kind, title, starts_on, ends_on, start, end, rooms, note] */
    public const EVENTS = [
        ['event', 'Pajama day', '2026-12-11', null, null, null, null, 'Wear your coziest pajamas! Slippers welcome.'],
        ['event', 'Cookie decorating', '2026-12-15', null, '10:00', '11:00', null, 'Please tell us about any food allergies.'],
        ['event', 'Holiday party', '2026-12-17', null, '14:30', '16:00', null, 'Families are welcome to join us for songs and snacks.'],
        ['event', 'Picture day retakes', '2026-12-18', null, '09:00', '11:00', null, 'For anyone who missed picture day or wants a retake.'],
        ['early_close', 'Christmas Eve', '2026-12-24', null, null, '13:00', null, 'Please pick up by 1:00 PM.'],
        ['event', 'Winter break camp', '2026-12-28', '2026-12-31', '08:00', '17:00', null, 'Full days for school-age children while schools are closed. Bring a packed lunch.'],
        ['early_close', "New Year's Eve", '2026-12-31', null, null, '15:00', null, 'Please pick up by 3:00 PM.'],
        ['event', 'Parent–teacher conferences', '2027-01-07', '2027-01-08', '16:00', '18:00', null, 'Sign up for a 15-minute slot at the front desk.'],
        ['event', 'Hearing and vision screening', '2027-01-14', null, '09:30', '11:30', null, null],
        ['event', 'Infant room open house', '2027-01-21', null, '17:00', '18:00', null, 'Meet the teachers and see the room.'],
        ['event', "Valentine's party", '2027-02-12', null, '15:00', '16:00', null, 'Children may bring cards for their classmates (no candy, please).'],
    ];

    public function handle(WeekSchedule $weeks, HolidayCalendar $calendar): int
    {
        if (app()->isProduction() && ! $this->option('undo') && ! $this->option('force')) {
            if (! $this->confirm('This app is running as production. Add the sample calendar anyway?', false)) {
                $this->warn('Nothing written.');

                return self::SUCCESS;
            }
        }

        return $this->option('undo') ? $this->undo($weeks, $calendar) : $this->write($weeks, $calendar);
    }

    private function write(WeekSchedule $weeks, HolidayCalendar $calendar): int
    {
        $director = User::where('role', 'admin')->orderBy('id')->first();
        $rules = 0;
        $holidayDays = 0;
        $closed = 0;
        $added = 0;

        foreach (self::HOLIDAYS as [$key, $reason, $type, $month, $day, $weekday, $nth]) {
            // A holiday the centre already has, under any name, is left alone.
            $taken = HolidayRule::where('key', self::KEY.$key)->exists()
                || HolidayRule::where('reason', $reason)->exists()
                || ($type === HolidayRule::FIXED && HolidayRule::where('type', HolidayRule::FIXED)->where('month', $month)->where('day', $day)->exists());
            $rule = new HolidayRule([
                'type' => $type, 'month' => $month, 'day' => $day, 'weekday' => $weekday, 'nth' => $nth,
                'observed' => $type === HolidayRule::FIXED, 'reason' => $reason, 'key' => self::KEY.$key, 'created_by' => $director?->id,
            ]);
            // Nor one whose day is already closed by hand: the rule would take
            // that closure over, and --undo would then open a day it never shut.
            $dates = collect(range((int) now()->year, (int) now()->year + HolidayCalendar::HORIZON_YEARS))->map(fn ($y) => $rule->dateIn($y))->filter();
            if ($taken || ClosureDay::whereIn('closed_on', $dates->all())->exists()) {
                continue;
            }

            $rule->save();
            $holidayDays += $calendar->materialiseRule($rule, null, $director)['closed'];
            $rules++;
        }

        foreach (self::CLOSED as [$day, $reason]) {
            if (ClosureDay::where('closed_on', $day)->exists() || $weeks->isFrozen(ScheduleWeek::startOf($day))) {
                continue;
            }
            $weeks->setClosure($day, true, $reason, $director);
            $closed++;
        }

        foreach (self::EVENTS as [$kind, $title, $from, $to, $start, $end, $rooms, $note]) {
            $event = CalendarEvent::firstOrCreate(['title' => $title, 'starts_on' => $from], [
                'kind' => $kind, 'ends_on' => $to, 'start_time' => $start, 'end_time' => $end,
                'rooms' => $rooms, 'detail' => $note, 'created_by' => $director?->id,
            ]);
            $added += $event->wasRecentlyCreated ? 1 : 0;
        }

        $this->info("Sample calendar added: {$rules} yearly holidays ({$holidayDays} closed days through ".(now()->year + HolidayCalendar::HORIZON_YEARS)."), {$closed} one-off closures, {$added} events and early closes.");
        $this->line('  Open /calendar?month=2026-12 and /holidays. Nothing was sent to families. Remove it with: php artisan demo:calendar --undo');

        return self::SUCCESS;
    }

    private function undo(WeekSchedule $weeks, HolidayCalendar $calendar): int
    {
        $rules = 0;
        foreach (HolidayRule::where('key', 'like', self::KEY.'%')->get() as $rule) {
            $calendar->forget($rule);
            $rules++;
        }

        $opened = 0;
        foreach (self::CLOSED as [$day, $reason]) {
            if (ClosureDay::where('closed_on', $day)->where('reason', $reason)->whereNull('holiday_rule_id')->exists() && ! $weeks->isFrozen(ScheduleWeek::startOf($day))) {
                $weeks->setClosure($day, false);
                $opened++;
            }
        }

        $removed = 0;
        foreach (self::EVENTS as [, $title, $from]) {
            $removed += CalendarEvent::where('title', $title)->whereDate('starts_on', $from)->delete();
        }

        $this->info("Sample calendar removed: {$rules} yearly holidays, {$opened} one-off closures opened again, {$removed} events and early closes.");

        return self::SUCCESS;
    }
}
