<?php

namespace App\Http\Controllers;

use App\Models\CalendarEvent;
use App\Models\ClosureDay;
use App\Services\Birthdays;
use App\Services\StaffNotices;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The centre's calendar: closed days and holidays (ClosureDay, set through
 * HolidayController so the register and staff schedule follow), events and
 * early closes (CalendarEvent), one month at a time.
 *
 * Every member of staff reads it; only the office adds or changes entries.
 * Every entry is for the whole centre and shows in the parent app's calendar.
 * Children's birthdays show too, for staff only (App\Services\Birthdays).
 */
class CalendarController extends Controller
{
    public function index(Request $request)
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? $request->query('month') : now()->format('Y-m');
        $first = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        $last = $first->copy()->endOfMonth();

        // The grid runs Monday to Sunday, from the week the month starts in.
        $gridStart = $first->copy()->startOfWeek(Carbon::MONDAY);
        $gridEnd = $last->copy()->endOfWeek(Carbon::SUNDAY);

        $closures = ClosureDay::betweenDates($gridStart, $gridEnd)->with('rule')->get()->keyBy(fn ($d) => $d->closed_on->toDateString());
        $events = CalendarEvent::betweenDates($gridStart, $gridEnd)->orderBy('starts_on')->orderBy('start_time')->get()
            ->values();

        // Children's birthdays (Dec 2026): worked out from each record's date
        // of birth, never stored as an entry, so they stay off the parent app.
        // A teacher sees the children in their own rooms; the office, everyone.
        $birthdays = app(Birthdays::class)->between($gridStart, $gridEnd, $request->user()->isAdmin() ? null : $request->user())
            ->groupBy(fn (array $b) => $b['date']->toDateString());

        $cells = [];
        for ($day = $gridStart->copy(); $day->lte($gridEnd); $day->addDay()) {
            $key = $day->toDateString();
            $cells[] = [
                'date' => $day->copy(),
                'inMonth' => $day->month === $first->month,
                'closure' => $closures[$key] ?? null,
                'events' => $events->filter(fn (CalendarEvent $e) => $e->coversDay($key))->values(),
                'birthdays' => $birthdays[$key] ?? collect(),
            ];
        }
        $weeks = array_chunk($cells, 7);

        // Coming up: the next two months from today, whichever month is shown.
        // Birthdays only for the next two weeks, so a big centre does not
        // push the closed days off the list.
        $today = Carbon::today();
        $upcoming = collect()
            ->merge(ClosureDay::betweenDates($today, $today->copy()->addMonths(2))->get()->map(fn (ClosureDay $d) => ['date' => $d->closed_on, 'kind' => 'closed', 'title' => $d->label(), 'when' => $d->closed_on->format('l, M j'), 'rooms' => 'Center closed']))
            ->merge(CalendarEvent::betweenDates($today, $today->copy()->addMonths(2))->get()
                ->map(fn (CalendarEvent $e) => ['date' => $e->starts_on, 'kind' => $e->kind, 'title' => $e->title, 'when' => $e->datesLabel().($e->timeLabel() ? ' · '.$e->timeLabel() : ''), 'rooms' => $e->forWholeCentre() ? null : $e->roomsLabel()]))
            ->merge(app(Birthdays::class)->between($today, $today->copy()->addDays(13), $request->user()->isAdmin() ? null : $request->user())
                ->map(fn (array $b) => ['date' => $b['date'], 'kind' => 'birthday', 'title' => $b['name'].' turns '.$b['turns'], 'when' => $b['date']->isToday() ? 'Today 🎉' : $b['date']->format('l, M j'), 'rooms' => $b['room'], 'child' => $b['child']->getKey()]))
            ->sortBy(fn ($u) => $u['date']->toDateString())->values()->take(12);

        // Today's birthday children, for the banner at the top of the page.
        $birthdaysToday = app(Birthdays::class)->between($today, $today, $request->user()->isAdmin() ? null : $request->user());

        return view('calendar.index', [
            'month' => $month,
            'first' => $first,
            'weeks' => $weeks,
            'events' => $events,
            'upcoming' => $upcoming,
            'birthdaysToday' => $birthdaysToday,
            'canEdit' => $request->user()->isAdmin(),
        ]);
    }

    public function store(Request $request)
    {
        if ($request->input('kind') === 'closed') {
            return $this->close($request);
        }

        $data = $this->validated($request);
        $event = CalendarEvent::create($data + ['created_by' => $request->user()->id]);
        app(StaffNotices::class)->calendarChanged($event, 'added', $request->user());

        return $this->done($request, $event, $event->title.' is on the calendar.');
    }

    public function update(Request $request, CalendarEvent $event)
    {
        $event->update($this->validated($request));
        if ($event->wasChanged()) {
            app(StaffNotices::class)->calendarChanged($event, 'changed', $request->user());
        }

        return $this->done($request, $event, $event->title.' is updated.');
    }

    /**
     * Dragged to another day: the whole entry moves, keeping its length, so a
     * two-day trip dragged by either day stays two days.
     */
    public function move(Request $request, CalendarEvent $event)
    {
        $data = $request->validate(['starts_on' => ['required', 'date_format:Y-m-d']], [], ['starts_on' => 'date']);

        $to = Carbon::parse($data['starts_on']);
        $length = $event->ends_on ? (int) $event->starts_on->diffInDays($event->ends_on) : 0;

        $event->update([
            'starts_on' => $to->toDateString(),
            'ends_on' => $length > 0 ? $to->copy()->addDays($length)->toDateString() : null,
        ]);
        if ($event->wasChanged()) {
            app(StaffNotices::class)->calendarChanged($event->fresh(), 'moved', $request->user());
        }

        return redirect()->route('calendar.index', ['month' => $to->format('Y-m')])
            ->with('success', $event->title.' moved to '.$event->fresh()->datesLabel().'.');
    }

    public function destroy(Request $request, CalendarEvent $event)
    {
        $month = $event->starts_on->format('Y-m');
        $event->delete();
        app(StaffNotices::class)->calendarChanged($event, 'cancelled', $request->user());

        return redirect()->route('calendar.index', ['month' => $month])->with('success', $event->title.' is off the calendar.');
    }

    /**
     * A closed day goes through the Holidays page's own code, which takes the
     * day off every room's attendance schedule and the staff schedule.
     */
    private function close(Request $request)
    {
        $request->validate([
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'title' => ['nullable', 'string', 'max:120'],
        ], [], ['starts_on' => 'date']);

        $request->merge([
            'closed_on' => $request->input('starts_on'),
            'reason' => $request->input('title'),
            'return' => 'calendar',
            'month' => substr($request->input('starts_on'), 0, 7),
        ]);

        return app(HolidayController::class)->store($request);
    }

    private function validated(Request $request): array
    {
        $early = $request->input('kind') === CalendarEvent::EARLY_CLOSE;

        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(CalendarEvent::KINDS))],
            'title' => [$early ? 'nullable' : 'required', 'string', 'max:120'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => [$early ? 'required' : 'nullable', 'date_format:H:i'],
            'detail' => ['nullable', 'string', 'max:500'],
        ], [
            'title.required' => 'Give the event a name, e.g. Picture day.',
            'end_time.required' => 'Say what time the center closes.',
            'ends_on.after_or_equal' => 'The last day cannot be before the first.',
        ], ['starts_on' => 'date', 'ends_on' => 'last day', 'start_time' => 'start time', 'end_time' => $early ? 'closing time' : 'end time']);

        if (! $early && filled($data['start_time'] ?? null) && filled($data['end_time'] ?? null) && $data['end_time'] <= $data['start_time']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['end_time' => 'The event must end after it starts.']);
        }

        return [
            'kind' => $data['kind'],
            'title' => filled($data['title'] ?? null) ? trim($data['title']) : CalendarEvent::KINDS[CalendarEvent::EARLY_CLOSE],
            'starts_on' => $data['starts_on'],
            'ends_on' => filled($data['ends_on'] ?? null) && $data['ends_on'] !== $data['starts_on'] ? $data['ends_on'] : null,
            'start_time' => $early ? null : ($data['start_time'] ?? null),
            'end_time' => $data['end_time'] ?? null,
            // Every entry is for the whole centre (Jordan, 9 Dec 2026): no room picker.
            'rooms' => null,
            'detail' => filled($data['detail'] ?? null) ? trim($data['detail']) : null,
        ];
    }

    /**
     * Back to the event's month. Nothing is texted from here: the office
     * announces from Messages (Jordan, 9 Dec 2026), and the parent app shows
     * the entry on its calendar anyway.
     */
    private function done(Request $request, CalendarEvent $event, string $message)
    {
        return redirect()->route('calendar.index', ['month' => $event->starts_on->format('Y-m')])->with('success', $message);
    }
}
