<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Models\Attendance;
use App\Models\AttendanceAmendment;
use App\Models\Child;
use App\Models\ClosureDay;
use App\Models\ScheduleSlot;
use App\Models\ScheduleWeek;
use App\Services\AttendanceProjection;
use App\Services\AttendanceSheet;
use App\Services\RoomCover;
use App\Services\ClassroomAssignment;
use App\Services\WeekSchedule;
use Illuminate\Validation\ValidationException;

class AttendanceController extends Controller
{
    /**
     * The week as a grid — Phase 3, as DirectorAttendance.dc.html draws it.
     *
     * A row per child, a cell per day (two for School Age), tapped through
     * not scheduled → absent → coming, with the times typed straight into
     * the cell. See App\Services\AttendanceWeek. The register this page was
     * before is index(), kept whole as the classic register.
     */
    public function week(Request $request, \App\Services\AttendanceWeek $week)
    {
        $selectedDate = trim((string) $request->input('date')) ?: today()->toDateString();
        validator(['date' => $selectedDate], ['date' => ['required', 'date_format:Y-m-d']])->validate();

        $user = $request->user();
        $room = ClassroomAssignment::fromQuery($request) ?: (trim((string) $request->input('room')) ?: null);
        $room = $room && in_array($room, ClassroomAssignment::rooms(), true) ? $room : null;

        $data = $week->build($user, Carbon::parse($selectedDate), $room, trim((string) $request->input('q', '')));

        $recent = Attendance::with('child')
            ->whereDate('attendance_date', today()->toDateString())
            ->whereHas('child', fn ($query) => $query->visibleTo($user))
            ->latest('signed_in_at')
            ->take(10)
            ->get()
            ->map(fn (Attendance $a) => [
                'name' => $a->child?->displayName() ?? 'Unknown',
                'room' => $a->child?->classroom,
                'in' => Child::timeShort($a->signed_in_at?->timezone(config('app.timezone'))),
                'out' => Child::timeShort($a->signed_out_at?->timezone(config('app.timezone'))),
            ])->values()->all();

        return view('attendance.week', [
            'w' => $data,
            'room' => $room,
            'q' => trim((string) $request->input('q', '')),
            'recent' => $recent,
            'date' => $selectedDate,
        ]);
    }

    /** One cell tapped, or times typed into it — see AttendanceWeek::apply(). */
    public function cell(Request $request, \App\Services\AttendanceWeek $week)
    {
        $data = $request->validate([
            'child_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'session' => ['required', 'in:AM,PM,FULL'],
            'state' => ['required', 'in:none,abs,pres'],
            'in' => ['nullable', 'string', 'max:12'],
            'out' => ['nullable', 'string', 'max:12'],
        ]);

        $child = Child::visibleTo($request->user())->findOrFail($data['child_id']);

        try {
            $week->apply($request->user(), $child, $data['date'], $data['session'], $data['state'], $data['in'] ?? null, $data['out'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['saved' => true] + $week->build($request->user(), Carbon::parse($data['date']), null, ''));
    }

    /**
     * Director Attendance's tap on today or a day gone: time → dot → Absent →
     * the same time back. See AttendanceWeek::step.
     */
    public function step(Request $request, \App\Services\AttendanceWeek $week)
    {
        $data = $request->validate([
            'child_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'session' => ['required', 'in:AM,PM,FULL'],
        ]);

        // Who may correct the register, as index() decides it.
        abort_unless($request->user()->isAdmin() || $request->user()->role === 'teacher', 403);
        $child = Child::visibleTo($request->user())->findOrFail($data['child_id']);

        try {
            return response()->json($week->step($request->user(), $child, $data['date'], $data['session']));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function index(WeekSchedule $weeks, AttendanceProjection $projector)
    {
            $user = request()->user();
            // A cleared date field arrives as null, not '', so fall back to today.
            $selectedDate = trim((string) request('date')) ?: today()->toDateString();
            validator(['date' => $selectedDate], ['date' => ['required', 'date_format:Y-m-d']])->validate();

            // Rooms are worked out from an age, so a birthday moves a child
            // without anyone touching the record. Catch up before reading the
            // roster, in case the nightly sweep is not running.
            ClassroomAssignment::syncAll();

            $selectedCarbon = Carbon::parse($selectedDate);
            $weekStart = $selectedCarbon->startOfWeek(Carbon::MONDAY);
            $weekDates = collect(range(0, 4))->map(fn ($offset) => $weekStart->copy()->addDays($offset));

            // Whoever this week belongs to, which on a week gone by includes
            // children who have since left.
            $children = Child::visibleTo($user)
                ->onRollDuring($weekStart->toDateString(), $weekDates->last()->toDateString())
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->get();

            // A week gone by shows the rooms as they were that week, not the
            // room a child has moved to since (QA C8).
            \App\Services\RoomHistory::apply($children, $weekDates->last());

            // The room chips are drawn from the same set, so a room that this
            // week holds only a leaver still has one to filter by.
            $classrooms = ClassroomAssignment::inOrder($children->pluck('classroom'));

            $attendanceRecords = Attendance::with(['child', 'returns'])
                // Date strings, not Carbon instances. attendance_date is a DATE
                // column; a Carbon binds as 'Y-m-d H:i:s', and SQLite compares
                // the two as text — so '2026-09-14' sorts before
                // '2026-09-14 00:00:00' and a sign-in on the Monday of the week
                // was silently dropped from the sheet. The same trap
                // ClosureDay::scopeBetweenDates documents, and Monday is not a
                // rare day to be missing. Every other range in the app already
                // binds strings; this one had been left behind.
                ->whereBetween('attendance_date', [
                    $weekDates->first()->toDateString(),
                    $weekDates->last()->toDateString(),
                ])
                ->whereHas('child', fn ($query) => $query->visibleTo($user))
                ->get();

            $attendanceMap = [];
            // The departures, kept apart from the arrivals: the sheet reads
            // arrivals on every cell and the cards read departures on every
            // card, and neither should have to unpick the other's shape.
            $outMap = [];
            // And the trips out and back between the two, for the cards to
            // print the day as it went: 8:05a–11:30a, 1:10p–. Sparser still.
            $returnsMap = [];
            $timezone = config('app.timezone');
            foreach ($attendanceRecords as $attendance) {
                $date = $attendance->attendance_date->toDateString();
                $session = $attendance->session ?? 'FULL';
                $attendanceMap[$attendance->child_id][$date][$session] = Child::timeShort($attendance->signed_in_at->timezone($timezone));

                if ($attendance->signed_out_at !== null) {
                    $outMap[$attendance->child_id][$date][$session] = Child::timeShort($attendance->signed_out_at->timezone($timezone));
                }

                if ($attendance->returns->isNotEmpty()) {
                    $returnsMap[$attendance->child_id][$date][$session] = self::returnTimes($attendance, $timezone);
                }
            }

            // Dashboard Statistics
            $totalChildren = $children->count();

            $presentToday = Attendance::whereDate('attendance_date', $selectedDate)
                ->whereHas('child', fn ($query) => $query->visibleTo($user))
                ->distinct()
                ->count('child_id');

            $absentToday = $totalChildren - $presentToday;

            $totalRooms = $classrooms->count();

            // Recent Sign-ins
            $recentAttendance = Attendance::with('child')
                ->whereDate('attendance_date', $selectedDate)
                ->whereHas('child', fn ($query) => $query->visibleTo($user))
                ->latest('signed_in_at')
                ->take(10)
                ->get();

            // Opening a week for the first time snapshots it from the week before,
            // so it must be asked for rather than happen by itself: browsing ahead
            // to look at next week would otherwise fill it in, and a week nobody
            // has planned would come back covered in ticks copied from this one.
            //
            // The week we are standing in is the exception. The centre always has
            // today's sheet, and making a teacher press a button before they can
            // sign a child in would be a door where there was none.
            $weekStartDate = $weekStart->toDateString();
            $isCurrentWeek = $weekStartDate === ScheduleWeek::startOf(today()->toDateString());

            // "Open" means open to this reader: their own rooms having boxes in
            // it. Another teacher having been here first builds their rooms, not
            // everybody's, so the week's row existing is no longer the question.
            $scheduleWeek = $weeks->isOpenFor($weekStartDate, $user) || $isCurrentWeek
                ? $weeks->open($weekStartDate, $user)
                : null;

            $weekIsOpen = $scheduleWeek !== null && $weeks->isOpenFor($weekStartDate, $user);

            $scheduleMap = [];

            // The hour a day to come is booked for, where one has been
            // agreed. Kept apart from the ticks rather than folded in with
            // them: the tick is a boolean the whole grid reads on every
            // box, and most days have no hour at all.
            $plannedMap = [];

            // The word on a day with no times — absent, or not coming after
            // all — so the register can draw Absent, and a dot a tap made
            // stays a dot in a week whose ticks are frozen (28 Oct 2026).
            $markMap = [];
            foreach (\App\Models\DssDayMark::whereBetween('marked_on', [$weekDates->first()->toDateString(), $weekDates->last()->toDateString()])->get() as $mark) {
                $markMap[$mark->child_id][$mark->marked_on->toDateString()] = $mark->mark;
            }
            // An absence a parent reported in the app shows as Absent too (QA
            // M-04, Dec 2026). It is read, never written as a DSS mark: those
            // stay the director's, and a mark of theirs wins.
            foreach (\App\Models\ParentAbsenceReport::whereBetween('absent_on', [$weekDates->first()->toDateString(), $weekDates->last()->toDateString()])->get() as $report) {
                $markMap[$report->child_id][$report->absent_on->toDateString()] ??= \App\Models\DssDayMark::ABSENT;
            }

            foreach (ScheduleSlot::where('week_start', $weekStartDate)->get() as $slot) {
                $date = $slot->slot_date->toDateString();

                $scheduleMap[$slot->child_id][$date][$slot->session] = (bool) $slot->is_scheduled;

                if ($slot->planned_time) {
                    $plannedMap[$slot->child_id][$date][$slot->session] = $slot->plannedTimeValue();
                }
            }

            // Once a week has ended its pattern is a record, so the checklist and
            // every copy control drop away rather than sitting there inert.
            $weekIsFrozen = $weeks->isFrozen($weekStartDate);
            $closedDays = ClosureDay::betweenDates($weekDates->first(), $weekDates->last())
                ->get()
                ->keyBy(fn ($day) => $day->closed_on->toDateString())
                ->map(fn ($day) => $day->reason ?: 'Center closed');

            // Nothing to tick in a week that has not been built, so the schedule
            // view and every copy control wait until it has.
            $canEditSchedule = ($user->isAdmin() || $user->role === 'teacher') && ! $weekIsFrozen && $weekIsOpen;

            // A finished week is a record of what did not happen. Offering to
            // build one now would write a plan into a week that is already over.
            $canOpenWeek = ($user->isAdmin() || $user->role === 'teacher') && ! $weekIsOpen && ! $weekIsFrozen;

            /*
             * Correcting a day already gone.
             *
             * A room teacher is the one who knows who actually turned up, so it
             * is not a director-only job. Any week that exists and has already
             * begun, finished ones included — those are exactly the weeks a
             * missing day is noticed in, when the month is being reconciled.
             *
             * Deliberately not $canEditSchedule: that one closes on a finished
             * week, and rightly so. The plan for a week that is over is over;
             * the record of what happened in it is still correctable, and every
             * correction is written to attendance_amendments.
             */
            $canAmendAttendance = ($user->isAdmin() || $user->role === 'teacher')
                && $weekIsOpen
                && $weekStartDate <= ScheduleWeek::startOf(today()->toDateString());

            // What has already been corrected in this week, so a row that was
            // not a live sign-in is visibly not one.
            $amendmentMap = AttendanceAmendment::mapForRange(
                $weekDates->first()->toDateString(),
                $weekDates->last()->toDateString()
            );

            // What the week is expected to look like: last week's actual
            // attendance, bounded by the enrolment dates and closures, measured
            // against the contracted hours. Worked out on every read from the
            // records as they stand, so a profile edited this morning is in the
            // forecast this afternoon. The ticks are untouched — see
            // AttendanceProjection for why the two are kept apart.
            $projection = $projector->forWeek($weekStartDate, $children);
            $projectionMap = $projection['expected'];
            $projectionChildren = $projection['children'];
            $projectionTotals = $projection['totals'];
            $projectionDayTotals = $projection['day_totals'];
            $projectionSource = $projection['source_week_start'];
            $projectionBasisLabels = AttendanceProjection::BASIS_LABELS;

            // Who is on the floor with each child: their room's rostered
            // teachers, over the hours the child is contracted for, on the days
            // they are ticked. Empty until a staff week has been generated —
            // the roster is the source, and there is nothing to claim without
            // one. See RoomCover, which reads the relationship RoomDemand built.
            $roomCover = app(RoomCover::class)->forWeek($weekStartDate, $children);

            // What the "open this week" prompt names, so the offer says which
            // week it is about to copy forward before it is accepted.
            $previousWeekStart = $canEditSchedule || $canOpenWeek ? $weeks->sourceFor($weekStartDate) : null;

            // The room the chips open on, when the address names one —
            // /attendance?infant — as the door screen does. Else everyone.
            $defaultRoom = ClassroomAssignment::fromQuery(request()) ?? '';

            // The sentence over the sheet, by the one rule every screen counts
            // by (RoomCounts, QA #2), for the room the page opens on — drawn
            // by the server so it is right before Alpine starts, and the same
            // figures the getters then keep moving. A day gone by, or a week
            // that has been locked, has nobody still to come (QA #3).
            $dayIsOver = \App\Services\RoomCounts::dayIsOver($selectedDate, $weekIsFrozen);
            // Late (RoomCounts::isLate): today only, more than an hour past an
            // agreed time. Shown beside "still to come", never as absent.
            $centreNow = now()->timezone(config('app.timezone'));
            $lateIds = [];
            if ($selectedDate === $centreNow->toDateString()) {
                $slotsToday = \App\Models\ScheduleSlot::whereDate('slot_date', $selectedDate)->where('is_scheduled', true)
                    ->whereIn('child_id', $children->pluck('id'))->get()->groupBy('child_id');
                $lateIds = $children->filter(fn (Child $child) => \App\Services\RoomCounts::isLate($child, $slotsToday[$child->id] ?? [], $centreNow))
                    ->pluck('id')->values()->all();
            }
            $dayCounts = \App\Services\RoomCounts::tally(
                $children->filter(fn (Child $child) => $defaultRoom === '' || $child->classroom === $defaultRoom)
                    // On the roll that day (RoomCounts::isEnrolled), or arrived:
                    // the week's rows include a child starting on Wednesday,
                    // who is not one of Monday's enrolled (QA, 16 Nov 2026).
                    ->filter(fn (Child $child) => \App\Services\RoomCounts::isEnrolled($child, $selectedDate) || ! empty($attendanceMap[$child->id][$selectedDate] ?? []))
                    ->map(function (Child $child) use ($selectedDate, $scheduleMap, $markMap, $attendanceMap, $lateIds) {
                        $mark = $markMap[$child->id][$selectedDate] ?? null;

                        return \App\Services\RoomCounts::child(
                            booked: in_array(true, $scheduleMap[$child->id][$selectedDate] ?? [], true) && $mark !== \App\Models\DssDayMark::NONE,
                            arrived: ! empty($attendanceMap[$child->id][$selectedDate] ?? []),
                            absent: $mark === \App\Models\DssDayMark::ABSENT,
                            late: in_array($child->id, $lateIds, true),
                        );
                    }),
                $dayIsOver,
            );

            // Here now (ChildPresence, QA Dec 2026): today only, a session
            // signed in and not signed out. "Arrived" above counts the ones
            // who have been and gone as well.
            $dayCounts['here'] = $selectedDate === $centreNow->toDateString()
                ? $children->filter(fn (Child $child) => $defaultRoom === '' || $child->classroom === $defaultRoom)
                    ->filter(fn (Child $child) => \App\Services\ChildPresence::hereFromSessions($attendanceMap[$child->id][$selectedDate] ?? [], $outMap[$child->id][$selectedDate] ?? []))
                    ->count()
                : null;

            // A room with more enrolled or expected than places wears a ⚠ on
            // its chip — warned, never blocked (QA, 16 Nov 2026).
            $centre = app(\App\Services\CentreSettings::class);
            // Checked by physical space: rooms that share one (UPK-4 and School
            // Age) are added together against its places (QA retest, 16 Nov 2026).
            $roomWarnings = array_filter(\App\Services\RoomCounts::capacityWarnings(\App\Services\RoomCounts::byRoom($selectedDate), $centre));

            return view('attendance.index', compact(
                'roomWarnings',
                'lateIds',
                'defaultRoom',
                'dayIsOver',
                'dayCounts',
                'children',
                'classrooms',
                'weekDates',
                'attendanceMap',
                'outMap',
                'returnsMap',
                'totalChildren',
                'presentToday',
                'absentToday',
                'totalRooms',
                'recentAttendance',
                'selectedDate',
                'scheduleWeek',
                'scheduleMap',
                'markMap',
                'canEditSchedule',
                'plannedMap',
                'canOpenWeek',
                'weekIsOpen',
                'previousWeekStart',
                'weekIsFrozen',
                'closedDays',
                'weekStartDate',
                'projectionMap',
                'projectionChildren',
                'projectionTotals',
                'projectionDayTotals',
                'projectionSource',
                'projectionBasisLabels',
                'roomCover',
                'canAmendAttendance',
                'amendmentMap'
            ));
    }

    /**
     * Take an arrival back off the register.
     *
     * The other half of a correction: a cell tapped by mistake, or the wrong
     * child in a room of two Levis. Without it Edit could only ever add, which
     * would make the sheet drift further from the truth rather than closer.
     *
     * Bounded exactly as signing in is — this week, never the future, and only
     * a child this person may see — because deleting a day is the more
     * consequential half of the pair, not the lesser one.
     */
    public function removeSignIn(Request $request)
    {
        $validated = $request->validate([
            'child_id' => 'required|exists:children,id',
            'attendance_date' => [
                'required',
                'date_format:Y-m-d',
                function ($attribute, $value, $fail) {
                    $today = now()->toDateString();

                    if ($value > $today) {
                        $fail(Carbon::parse($value)->format('l, M j').' has not happened yet, '
                            .'so there is nothing on it to take off.');
                    }
                },
            ],
            'session' => 'nullable|in:AM,PM,FULL',
        ]);

        $child = Child::visibleTo($request->user())->findOrFail($validated['child_id']);

        $session = $validated['session'] ?? 'FULL';

        $attendance = Attendance::where('child_id', $child->id)
            ->whereDate('attendance_date', $validated['attendance_date'])
            ->where('session', $session)
            ->first();

        // Written down before it goes, and with the time that was on it: a
        // deletion leaves nothing in `attendances` to ask about afterwards, so
        // this is the only place the old value can survive.
        if ($attendance) {
            AttendanceAmendment::record(
                AttendanceAmendment::REMOVED,
                $attendance,
                $request->user(),
                $attendance->signed_in_at
            );

            $attendance->delete();
        }

        return response()->json(['success' => true, 'removed' => $attendance ? 1 : 0]);
    }

    /**
     * Change the hour on an arrival already recorded.
     *
     * The commonest correction there is — the child was here, the tap came
     * late — and until now the only way to make it was to take the arrival off
     * and put it back, which wrote two amendments to say one thing. The row
     * keeps its identity; the time on it moves; and for a day already gone
     * the move is written down with who made it.
     *
     * Today included. An arrival tapped at 9:20 for a child who walked in at
     * 8:45 is wrong today as much as it will be next month, and the person who
     * knows is standing at the sheet now.
     */
    public function retime(Request $request)
    {
        $validated = $request->validate([
            'child_id' => 'required|exists:children,id',
            'attendance_date' => [
                'required',
                'date_format:Y-m-d',
                function ($attribute, $value, $fail) {
                    if ($value > now()->toDateString()) {
                        $fail(Carbon::parse($value)->format('l, M j').' has not happened yet, '
                            .'so there is no arrival on it to move.');
                    }
                },
            ],
            'session' => 'nullable|in:AM,PM,FULL',
            // One or both. The out time was never correctable anywhere until
            // Check In's Edit mode needed it: a child who left at four and was
            // clocked out at six is a day paid wrong, and nothing could say so.
            'signed_in_time' => ['nullable', 'required_without:signed_out_time', 'date_format:H:i'],
            'signed_out_time' => ['nullable', 'required_without:signed_in_time', 'date_format:H:i'],
        ]);

        $child = Child::visibleTo($request->user())->findOrFail($validated['child_id']);
        $session = $validated['session'] ?? 'FULL';

        $attendance = Attendance::where('child_id', $child->id)
            ->whereDate('attendance_date', $validated['attendance_date'])
            ->where('session', $session)
            ->first();

        if (! $attendance) {
            return response()->json([
                'message' => $child->displayName().' has no arrival recorded on '
                    .Carbon::parse($validated['attendance_date'])->format('l, M j').' to move.',
            ], 422);
        }

        $timezone = config('app.timezone');

        if (filled($validated['signed_in_time'] ?? null)) {
            $attendance->signed_in_at = Carbon::parse($validated['attendance_date'].' '.$validated['signed_in_time'], $timezone);
        }

        if (filled($validated['signed_out_time'] ?? null)) {
            $attendance->signed_out_at = Carbon::parse($validated['attendance_date'].' '.$validated['signed_out_time'], $timezone);
        }

        /*
         * A departure before the arrival is not a correction of anything.
         *
         * Compared by the minute, and the same minute is allowed. The arrival
         * is stamped to the second; a clock-out arrives as hours and minutes,
         * so a child clocked in at 4:13:27 and out at 4:13 read as leaving
         * before arriving and the clock-out was refused — a director who
         * pressed in by mistake, or was trying the register, was then stuck
         * with an open row until the clock ticked over. A stay of no minutes
         * is an odd row, but it is the row that was asked for.
         */
        if ($attendance->signed_out_at !== null && $attendance->signed_out_at->lt($attendance->signed_in_at->copy()->startOfMinute())) {
            return response()->json([
                'message' => 'The leaving time has to be after the arrival — '
                    .Child::timeShort($attendance->signed_in_at->timezone($timezone)).'.',
            ], 422);
        }

        $attendance->save();

        // The new hour is what the register now says; the old one survives
        // only here. record() writes nothing for today, deliberately — see it.
        $amendment = AttendanceAmendment::record(
            AttendanceAmendment::RETIMED,
            $attendance,
            $request->user(),
            $attendance->signed_in_at
        );

        return response()->json([
            'success' => true,
            'attendance_id' => $attendance->id,
            'time' => Child::timeShort($attendance->signed_in_at->timezone($timezone)),
            'out_time' => Child::timeShort($attendance->signed_out_at?->timezone($timezone)),
            'amendment' => $amendment ? [
                'action' => $amendment->action,
                'by' => $request->user()->name,
                'on' => $amendment->created_at->format('M j'),
            ] : null,
        ]);
    }
    /**
     * The week as a page for the clipboard.
     *
     * The same children and the same slots the sign-in grid shows, arranged
     * for landscape Letter by AttendanceSheet. Nothing is written by looking:
     * a week nobody has opened prints as an empty page rather than being built
     * on the way to the printer.
     */
    public function print(AttendanceSheet $sheet)
    {
        $user = request()->user();
        $selectedDate = trim((string) request('date')) ?: today()->toDateString();
        validator(['date' => $selectedDate], ['date' => ['required', 'date_format:Y-m-d']])->validate();

        ClassroomAssignment::syncAll();

        /*
         * One week, or the month that week falls in.
         *
         * A month is the same sheet several times over rather than a different
         * one: twenty-two weekday columns will not fit across a page, and a
         * register nobody can write on is not a register. So each week keeps
         * the layout the centre already knows and takes a page of its own.
         *
         * Whole weeks, including the days either side of the month boundary.
         * The alternative is a two-column page in the first week of November,
         * which reads as a printing fault rather than as a month starting on a
         * Wednesday — and those days have to be signed for by somebody too.
         */
        $range = request('range') === 'month' ? 'month' : 'week';
        $selected = Carbon::parse($selectedDate);
        // The same roster the screen shows for this range, so a printed week
        // gone by carries the children who were in it.
        $printFrom = $range === 'month'
            ? $selected->copy()->startOfMonth()->startOfWeek(Carbon::MONDAY)
            : $selected->copy()->startOfWeek(Carbon::MONDAY);
        $printTo = $range === 'month'
            ? $selected->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY)
            : $printFrom->copy()->addDays(4);

        $children = Child::visibleTo($user)
            ->onRollDuring($printFrom->toDateString(), $printTo->toDateString())
            ->get();

        // Where "back to attendance" and the other range's link should land.
        $shared = [
            'range' => $range,
            'weekStart' => $selected->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
            'selectedDate' => $selectedDate,
        ];

        // The month is its own page rather than five weekly ones stapled
        // together � see AttendanceSheet::buildMonth for why the geometry has
        // to change rather than repeat.
        if ($range === 'month') {
            return view('attendance.print-month', $sheet->buildMonth($selectedDate, $children) + $shared);
        }

        return view('attendance.print', [
            'sheets' => collect([$sheet->build($shared['weekStart'], $children)]),
            'rangeLabel' => null,
        ] + $shared);
    }


    /**
     * Build a week, because somebody said so.
     *
     * The only way a week that is not the current one comes into being. It is a
     * button rather than a side effect of looking, so "next week is empty" stays
     * true until the centre has actually planned it — and so the copy forward
     * happens at a moment someone chose.
     */
    public function openWeek(Request $request, WeekSchedule $weeks)
    {
        $validated = $request->validate([
            'week_start' => ['required', 'date_format:Y-m-d'],
        ]);

        $weekStart = ScheduleWeek::startOf($validated['week_start']);

        if ($weeks->isFrozen($weekStart)) {
            return back()->with('warning', 'That week has already ended — a finished week cannot be planned.');
        }

        if ($weeks->isOpen($weekStart)) {
            return redirect()->route('attendance.classic', ['date' => $weekStart]);
        }

        $week = $weeks->open($weekStart, $request->user());
        $source = $week->copied_from_week_start;

        return redirect()
            ->route('attendance.classic', ['date' => $weekStart])
            ->with('success', $source
                ? 'Week opened from '.$source->format('M j').' copy.'
                : 'Week opened. Nothing came before it, so the days start from each child\'s record.');
    }

    /** A row's trips out and back, as short clock strings: [[left, back], ...]. */
    private static function returnTimes(Attendance $attendance, string $timezone): array
    {
        return $attendance->returns
            ->map(fn ($return) => [
                Child::timeShort($return->left_at->timezone($timezone)),
                Child::timeShort($return->returned_at->timezone($timezone)),
            ])
            ->values()
            ->all();
    }

    /**
     * A child clocked out who is back in the room.
     *
     * The row is not reopened by forgetting its departure: that hour becomes
     * the left-at of a return, the moment of coming back its returned-at, and
     * the row's own departure is cleared until the next clock-out sets it —
     * so the row still reads first in, last out, and everything between is
     * on the returns. See the attendance_returns migration.
     *
     * Today it is the door; for a day gone the time of return has to be
     * given, since "now" is not on that day.
     */
    public function returnIn(Request $request)
    {
        $validated = $request->validate([
            'child_id' => 'required|exists:children,id',
            'attendance_date' => [
                'required',
                'date_format:Y-m-d',
                function ($attribute, $value, $fail) {
                    if ($value > now()->toDateString()) {
                        $fail(Carbon::parse($value)->format('l, M j').' has not happened yet, '
                            .'so nobody has come back on it.');
                    }
                },
            ],
            'session' => 'nullable|in:AM,PM,FULL',
            'returned_time' => ['nullable', 'date_format:H:i', 'required_unless:attendance_date,'.now()->toDateString()],
        ]);

        $child = Child::visibleTo($request->user())->findOrFail($validated['child_id']);
        $session = $validated['session'] ?? 'FULL';
        $timezone = config('app.timezone');

        $attendance = Attendance::where('child_id', $child->id)
            ->whereDate('attendance_date', $validated['attendance_date'])
            ->where('session', $session)
            ->first();

        if (! $attendance || $attendance->signed_out_at === null) {
            return response()->json([
                'message' => $child->displayName().' has not been clocked out on '
                    .Carbon::parse($validated['attendance_date'])->format('l, M j').', so there is nothing to come back from.',
            ], 422);
        }

        $returnedAt = filled($validated['returned_time'] ?? null)
            ? Carbon::parse($validated['attendance_date'].' '.$validated['returned_time'], $timezone)
            : now();

        if ($returnedAt->lte($attendance->signed_out_at)) {
            return response()->json([
                'message' => 'Coming back has to be after leaving — '
                    .Child::timeShort($attendance->signed_out_at->timezone($timezone)).'.',
            ], 422);
        }

        $attendance->returns()->create([
            'left_at' => $attendance->signed_out_at,
            'returned_at' => $returnedAt,
            'performed_by' => $request->user()?->id,
        ]);

        $attendance->signed_out_at = null;
        $attendance->save();
        $attendance->load('returns');

        return response()->json([
            'success' => true,
            'attendance_id' => $attendance->id,
            'time' => Child::timeShort($attendance->signed_in_at->timezone($timezone)),
            'out_time' => null,
            'returns' => self::returnTimes($attendance, $timezone),
        ]);
    }

    public function signIn(Request $request)
{

    $validated = $request->validate([
        'child_id' => 'required|exists:children,id',
        'attendance_date' => [
            'required',
            'date_format:Y-m-d',
            /*
             * Today, or a day already gone inside the week on screen.
             *
             * Today is the ordinary case and needs no explaining. The days
             * behind it are the correction: a child was here on Monday and
             * nobody tapped the cell, and the register has to be able to say
             * so. The sheet only offers those cells once somebody has pressed
             * Edit — but that is an affordance against accidents, not an
             * authorisation, so the boundary is drawn here where it counts.
             *
             * One thing stays refused: a date ahead of today, because an
             * arrival that has not happened is not a correction but a guess.
             *
             * Earlier weeks are open too, including weeks the centre has
             * already reported and billed from. That is a deliberate loosening
             * of the frozen-week rule and it is why every such change is
             * written to attendance_amendments — the row can move, but not
             * quietly. The ticked schedule of a finished week stays locked; it
             * is the plan, and the plan is over.
             */
            function ($attribute, $value, $fail) {
                $today = now()->toDateString();

                if ($value > $today) {
                    // Named dates, because the sheet shows a whole week at once
                    // and "today" alone does not say which column to use.
                    $fail(Carbon::parse($value)->format('l, M j').' has not happened yet — '
                        .now()->format('l, M j').' is the last day that can be signed in.');

                    return;
                }
            },

            /*
             * On the roll that day.
             *
             * The sheet draws no cell for a day outside a child's enrolment
             * dates — it draws a dash — so this is never reached by tapping.
             * It is reached by a stale tab: a page opened on Friday, a leaving
             * date entered on Monday, and the Friday tab still offering cells
             * that no longer exist. Billing a day a child was not enrolled for
             * is the kind of error nobody finds until an audit.
             */
            function ($attribute, $value, $fail) use ($request) {
                $child = Child::find($request->input('child_id'));

                // Archived is read-only until restored, and a pending child
                // has not started: neither has a day to sign in.
                if ($child && ($child->isArchived() || $child->isPending())) {
                    $fail($child->displayName().($child->isArchived()
                        ? ' is archived — restore the record before changing its attendance.'
                        : ' has not started yet.'));

                    return;
                }

                if ($child && ! $child->isEnrolledOn($value)) {
                    $fail($child->displayName().' was not on the roll on '
                        .Carbon::parse($value)->format('l, M j').'.');
                }
            },
        ],

        /*
         * The halves of the day a child's room actually uses.
         *
         * School Age is signed in by morning and afternoon; every other room is
         * signed in once for the whole day. The list is not a matter of
         * preference — an AM row for a Toddler is a half day of attendance
         * against a child who has no half days, which is a billing figure that
         * cannot be reconciled against anything.
         *
         * The sheet builds its cells from the child's own session list, so this
         * too is a boundary check rather than a thing a person can trip over.
         */
        'session' => [
            'nullable',
            'in:AM,PM,FULL',
            function ($attribute, $value, $fail) use ($request) {
                $child = Child::find($request->input('child_id'));

                if (! $child) {
                    return;
                }

                $sessions = $child->sessions();

                if (! in_array($value ?? 'FULL', $sessions, true)) {
                    $fail(count($sessions) > 1
                        ? $child->classroom.' is signed in by half day — choose AM or PM.'
                        : $child->classroom.' is signed in once for the whole day, not by half.');
                }
            },
        ],

        /*
         * The hour they arrived, when somebody is entering it rather than
         * witnessing it. Optional: at the door the tap is the moment, and the
         * sheet sends nothing here. In Edit mode the time is typed, and a
         * typed time is the correction — so it is taken as given, on today as
         * on any other day.
         */
        'signed_in_time' => ['nullable', 'date_format:H:i'],

        /*
         * The health check taken as the child came in.
         *
         * Optional here and required by the screen, which is a deliberate
         * split. The sheet will not let a person save a check-in without
         * choosing a code, because the point is that somebody looked. But the
         * door kiosk signs children in with no member of staff present to
         * judge a symptom, and a correction typed into last Tuesday is a
         * check nobody performed — both of those record no code and read as
         * "not recorded", which is true, rather than as 0, which would be a
         * claim that somebody looked and saw nothing.
         */
        'health_code' => ['nullable', 'integer', 'between:0,255'],
        'health_note' => ['nullable', 'string', 'max:120'],
    ]);

    $validated['session'] = $validated['session'] ?? 'FULL';

    $child = Child::visibleTo($request->user())->findOrFail($validated['child_id']);

    /*
     * When to say they arrived.
     *
     * Today it is the moment the cell was tapped, which is the whole point of
     * a sign-in sheet. A day already gone has no such moment — nobody is
     * standing at the door — so it takes the hours that day was agreed for:
     * the child's own drop-off time, or the hour the centre opens if none has
     * been agreed. Stamping now() would write this afternoon onto Monday.
     */
    $signedInAt = match (true) {
        // Typed: that is the fact being recorded, whichever day it is.
        filled($validated['signed_in_time'] ?? null)
            => Carbon::parse($validated['attendance_date'].' '.$validated['signed_in_time'], config('app.timezone')),
        $validated['attendance_date'] === now()->toDateString() => now(),
        default => Carbon::parse($validated['attendance_date'].' '.Child::timeInputValue($child->drop_off_time ?: Child::DAY_OPENS_AT)),
    };

    $attendance = Attendance::firstOrCreate(
        [
            'child_id' => $child->id,
            'attendance_date' => $validated['attendance_date'],
            'session' => $validated['session'],
        ],
        [
            'signed_in_at' => $signedInAt,
        ]
    );

    // The code goes on with the arrival, in the same breath, and writes its
    // own audit entry — see HealthScreening. Only on a row being created:
    // tapping an existing cell must not silently overwrite a code somebody
    // recorded this morning.
    if ($attendance->wasRecentlyCreated && $request->filled('health_code')) {
        app(\App\Services\HealthScreening::class)->record(
            $attendance,
            \App\Models\HealthAudit::IN,
            (int) $validated['health_code'],
            $validated['health_note'] ?? null,
            $request->user(),
        );
    }

    // A day already gone did not get this row by somebody tapping a cell with
    // the child in front of them, so the register should not pretend it did.
    $amendment = $attendance->wasRecentlyCreated
        ? AttendanceAmendment::record(AttendanceAmendment::ADDED, $attendance, $request->user())
        : null;

    $attendance->load('child');

    return response()->json([
        'success' => true,
        'created' => $attendance->wasRecentlyCreated,
        // The row's own id, so a screen that records the arrival can go on
        // to record its checks against it without a reload.
        'attendance_id' => $attendance->id,
        'time' => Child::timeShort($attendance->signed_in_at->timezone(config('app.timezone'))),
        'amendment' => $amendment ? [
            'action' => $amendment->action,
            'by' => $request->user()->name,
            'on' => $amendment->created_at->format('M j'),
        ] : null,
        'child' => [
            // The reader's own format, so a row that arrives from a sign-in
            // matches the sixty already on the sheet above it.
            'name' => $attendance->child->displayName(),
            'classroom' => $attendance->child->classroom,
        ],
        'session' => $attendance->session,
        'health_in_code' => $attendance->health_in_code,
        'health_in_note' => $attendance->health_in_note,
        'sick' => $attendance->isSick(),
    ]);
}

}
