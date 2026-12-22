<?php

namespace App\Http\Controllers;

use App\Models\LoginEvent;
use App\Models\StaffRule;
use App\Models\StaffScheduleWeek;
use App\Models\StaffShift;
use App\Models\StaffTimeOff;
use App\Models\TimesheetPeriod;
use App\Models\User;
use App\Services\ClassroomAssignment;
use App\Services\LoginTypes;
use App\Services\PaidHours;
use App\Services\TimeClock;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The Staff page — Phase 5 of docs/work.md, as Staff.dc.html draws it.
 *
 * Everyone on the team down the left with where they stand this minute, and
 * one person on the right under four tabs: Details, Rules, Attendance, Time
 * off. Director only, like every staff screen: it carries pay, a card and a
 * PIN that is somebody's identity at the clock.
 *
 * Rules keep their own controller (StaffRuleController) and routes; this
 * page is only another place they are read from and posted to.
 */
class StaffController extends Controller
{
    public const TABS = ['details', 'rules', 'attendance', 'off', 'access'];

    public function __construct(private TimeClock $clock) {}

    /** The page with the first person on the list open. */
    public function index(Request $request)
    {
        $people = $this->people();
        $first = $people->first(fn (User $u) => ! $u->isOffSchedule()) ?? $people->first();

        return $this->page($request, $first);
    }

    public function show(Request $request, User $staff)
    {
        abort_unless(in_array($staff->role, ['teacher', 'admin'], true), 404);

        return $this->page($request, $staff);
    }

    /** Everyone on the list as a spreadsheet. */
    public function export()
    {
        $rows = [['Staff ID', 'Name', 'Legal name', 'Job', 'Employment', 'Home room', 'Mobile', 'Email', 'Start date', 'ASPIRE ID', 'Status today']];
        $status = $this->statusesFor($this->people());

        foreach ($this->people() as $person) {
            $rows[] = [
                $person->staffId(), $person->name, $person->legal_name, $person->jobRole(), $person->employmentLabel(),
                $person->classroom, $person->phone, $person->email, $person->start_date?->toDateString(), $person->aspire_id,
                $status[$person->id]['text'],
            ];
        }

        return $this->csv($rows, 'staff-'.today()->toDateString().'.csv');
    }

    /** The Details tab, saved. */
    public function update(Request $request, User $staff)
    {
        abort_unless(in_array($staff->role, ['teacher', 'admin'], true), 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($staff)],
            'emergency_contact' => ['nullable', 'string', 'max:255'],
            'emergency_phone' => ['nullable', 'string', 'max:40'],
            'transport' => ['nullable', 'string', 'max:255'],
            'employment' => ['nullable', Rule::in(StaffRule::EMPLOYMENT), function ($attribute, $value, $fail) use ($request, $staff) {
                // Inactive signs them out at once (QA, 22 Dec 2026): not yourself.
                if ($value === 'INACTIVE' && $staff->is($request->user())) {
                    $fail('You can’t make your own account inactive — it would sign you out. Ask another director.');
                }
            }],
            'job_role' => ['nullable', Rule::in(User::JOB_ROLES)],
            // What they sign in as (LoginTypes). Director makes an admin, so
            // only the owner may choose it — refused before anything is saved.
            // The other workspaces they may pick at sign-in (App\Services\StaffRoles).
            // Chores, Kitchen, Director (App\Services\StaffRoles::WORKSPACES);
            // Director only from the director — refused before anything is saved.
            'allowed_roles' => ['nullable', 'array'],
            'allowed_roles.*' => [Rule::in(\App\Services\StaffRoles::WORKSPACES), function ($attribute, $value, $fail) use ($request) {
                if ($value === 'director' && $request->boolean('director_shown') && ! LoginTypes::canGrantDirector($request->user())) {
                    $fail('Only the director can give someone a Director login.');
                }
            }],
            'classroom_teacher' => ['nullable', 'boolean'],
            'login_type' => ['nullable', Rule::in(LoginTypes::options()), function ($attribute, $value, $fail) use ($request) {
                if ($value === 'director' && ! LoginTypes::canGrantDirector($request->user())) {
                    $fail('Only the director can give someone a Director login.');
                }
            }],
            'classroom' => ['nullable', Rule::in(ClassroomAssignment::rooms())],
            'start_date' => ['nullable', 'date'],
            'aspire_id' => ['nullable', 'string', 'max:40'],
            'evaluation_score' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'pay_rate' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'direct_deposit' => ['nullable', 'boolean'],
        ]);

        // The home room is also the first assigned classroom: the roster,
        // the check-in screen and the schedule all read that list.
        $rooms = array_values(array_filter(array_unique(array_merge(
            array_filter([$data['classroom'] ?? null]),
            $staff->assignedClassrooms(),
        ))));
        if (($data['classroom'] ?? null) === null && $rooms !== []) {
            $data['classroom'] = $rooms[0];
        }
        $data['classrooms'] = $rooms;
        $data['direct_deposit'] = $request->boolean('direct_deposit');

        // Pay is the director's to see and so the director's to change. Not
        // refused — the rest of the form is fine — just left as it was.
        if (! Gate::forUser($request->user())->allows('view-pay')) {
            unset($data['pay_rate'], $data['direct_deposit']);
        }

        $loginType = $data['login_type'] ?? null;
        unset($data['login_type'], $data['allowed_roles'], $data['classroom_teacher']);

        $wasInactive = $staff->employment === 'INACTIVE';
        $staff->fill($data);

        // Pay access is a permission the owner grants here (gate 'grant-pay').
        // Only admin accounts can hold it; anyone else's save leaves it as it was.
        if ($request->has('can_view_pay') && Gate::forUser($request->user())->allows('grant-pay')) {
            $staff->forceFill(['can_view_pay' => $staff->isAdmin() && $request->boolean('can_view_pay')]);
        }

        // The job and the login are separate (QA B-34): the job saved here is
        // never rewritten by the login, nor the login by the job. A refused
        // login change undoes the whole save, so nothing is half-written.
        \Illuminate\Support\Facades\DB::transaction(function () use ($staff, $loginType, $request) {
            $staff->save();
            // The Role decides access now (Jordan, 23 Dec 2026); a form
            // without the flag (older ones, the tests' own) still sends boxes.
            if ($request->boolean('access_from_role')) {
                \App\Services\StaffRoles::applyJobRole($staff, $staff->job_role, $request->user(), $request->boolean('confirm_remove_admin'));
            } else {
                \App\Services\StaffRoles::applyForm($staff, $request, $loginType, $request->user(), $request->boolean('confirm_remove_admin'));
            }
        });

        // Made Inactive (QA, 22 Dec 2026): every open session ends now, and a
        // remember-me cookie stops working; SignOutInactiveStaff catches the
        // rest on their next click. Active again: they sign in as before.
        if (! $wasInactive && $staff->employment === 'INACTIVE') {
            $staff->setRememberToken(\Illuminate\Support\Str::random(60));
            $staff->save();
            $staff->endSessions();
        }

        // Took away their own admin access: this page is a director's, so not
        // back here but to the home of the role they still have.
        if ($staff->is($request->user()) && ! $staff->fresh()->isAdminAccount()) {
            return \App\Services\StaffRoles::afterOwnAdminRemoved($request);
        }

        return redirect()->route('staff.show', [$staff, 'tab' => 'details'])->with('success', $staff->name.'’s details saved.');
    }

    /**
     * A new password, typed by the director and handed over in person — the
     * way it was before the emailed temporary password, which is off at
     * Jordan's request (4 Nov 2026). The old one stops working at once, and
     * nothing is mailed. Same rule as every other password form
     * (App\Support\NewPassword), typed twice.
     */
    public function setPassword(Request $request, User $staff)
    {
        abort_unless(in_array($staff->role, ['teacher', 'admin'], true), 404);

        $data = $request->validate([
            'password' => \App\Support\NewPassword::rules($staff),
        ], \App\Support\NewPassword::messages());

        $staff->forceFill([
            'password' => Hash::make($data['password']),
            'must_change_password' => false,
            'temp_password_expires_at' => null,
        ])->save();

        rescue(fn () => LoginEvent::create([
            'user_id' => $staff->id,
            'by_user_id' => $request->user()->id,
            'email' => $staff->email,
            'outcome' => LoginEvent::PASSWORD_SET,
            'method' => 'director',
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
        ]), null, false);

        return redirect()->route('staff.show', [$staff, 'tab' => 'details'])
            ->with('success', $staff->name.'’s password has been set. Give it to them in person.');
    }

    /** The Attendance tab's rows as a spreadsheet. */
    public function attendanceExport(Request $request, User $staff)
    {
        abort_unless(in_array($staff->role, ['teacher', 'admin'], true), 404);

        $attendance = $this->attendance($staff, $request);
        $rows = [['Day', 'Room', 'Scheduled', 'In', 'Out', 'Hours', 'Status']];

        foreach ($attendance['rows'] as $row) {
            $rows[] = [$row['day'], $row['room'], $row['sched'], $row['in'], $row['out'], $row['hrs'], $row['status']];
        }

        return $this->csv($rows, str($staff->name)->slug().'-attendance-'.$attendance['from'].'-to-'.$attendance['to'].'.csv');
    }

    public function storeTimeOff(Request $request, User $staff)
    {
        abort_unless(in_array($staff->role, ['teacher', 'admin'], true), 404);

        $staff->timeOff()->create($this->timeOffData($request) + ['created_by' => $request->user()->id]);

        return redirect()->route('staff.show', [$staff, 'tab' => 'off'])->with('success', 'Saved. The Schedule treats it as a Must for that date.');
    }

    public function updateTimeOff(Request $request, User $staff, StaffTimeOff $timeOff)
    {
        abort_unless($timeOff->user_id === $staff->id, 404);

        $timeOff->update($this->timeOffData($request));

        return redirect()->route('staff.show', [$staff, 'tab' => 'off'])->with('success', 'Updated.');
    }

    public function destroyTimeOff(User $staff, StaffTimeOff $timeOff)
    {
        abort_unless($timeOff->user_id === $staff->id, 404);

        $timeOff->delete();

        return redirect()->route('staff.show', [$staff, 'tab' => 'off'])->with('success', 'Removed.');
    }

    /* ---- the page ---- */

    private function page(Request $request, ?User $selected)
    {
        // An unknown tab opens Details rather than a 404 (QA, 22 Dec 2026), as
        // does Access while permissions are switched off.
        $tab = (string) $request->input('tab', 'details');
        if (! in_array($tab, self::TABS, true) || ($tab === 'access' && ! \App\Services\Permissions::enabled())) {
            $tab = 'details';
        }

        $people = $this->people();
        $statuses = $this->statusesFor($people);

        $data = [
            'people' => $people->filter(fn (User $u) => ! $u->isOffSchedule())->values(),
            // Administrator accounts in a section of their own (Jordan, 22 Dec
            // 2026), so the office can find them to set their kiosk PIN; they
            // used to sit in the small grey list below.
            'admins' => $people->filter(fn (User $u) => $u->isAdminAccount() && $u->employment !== 'INACTIVE')->values(),
            // Kitchen staff in a section of their own (Jordan, 23 Dec 2026):
            // on the team, off the schedule and the ratios.
            'kitchen' => $people->filter(fn (User $u) => $this->isKitchenStaff($u))->values(),
            'offSchedule' => $people->filter(fn (User $u) => $u->isOffSchedule() && ! ($u->isAdminAccount() && $u->employment !== 'INACTIVE') && ! $this->isKitchenStaff($u))->values(),
            'statuses' => $statuses,
            'selected' => $selected,
            'tab' => $tab,
            'rooms' => ClassroomAssignment::rooms(),
        ];

        if ($selected === null) {
            return view('staff.index', $data);
        }

        $selected->load('staffRules');

        $data += [
            'status' => $statuses[$selected->id] ?? ['key' => 'off', 'dot' => '#e7e9f0', 'text' => 'Off today', 'tone' => 'mut'],
            'rules' => $selected->staffRules->sortByDesc(fn ($rule) => $rule->isHard())->values(),
            'colleagues' => User::teachers()->whereKeyNot($selected->getKey())->pluck('name'),
            'clockTimes' => $this->clockTimes(),
            'cardReady' => StaffCardController::pendingFor($selected),
            'lastSignIn' => LoginEvent::where('user_id', $selected->id)->where('outcome', LoginEvent::SUCCESS)->latest('created_at')->value('created_at'),
            // Admin access given or taken away, newest first (B-34 follow-up).
            'accessChanges' => LoginEvent::with('by')->where('user_id', $selected->id)->whereIn('outcome', LoginEvent::ACCESS_CHANGES)->latest('created_at')->latest('id')->take(10)->get(),
            'attendance' => $tab === 'attendance' ? $this->attendance($selected, $request) : null,
            'timeOff' => $tab === 'off' ? $this->timeOff($selected) : null,
            // Permissions (Dec 2026): the Access tab.
            'access' => $tab === 'access' ? $this->access($selected, $request) : null,
        ];

        return view('staff.index', $data);
    }

    /**
     * The Access tab: every permission, what each of this person's roles
     * gives, and their own changes. Director is everything, so only the
     * other roles are listed.
     */
    private function access(User $staff, Request $request): array
    {
        return \App\Services\Permissions::accessFor($staff, $request->user());
    }

    /** Everybody on the team, the teachers first and the office after. */
    /** Active Kitchen staff: a Kitchen login, or a non-admin whose Role is Kitchen. */
    private function isKitchenStaff(User $u): bool
    {
        return $u->employment !== 'INACTIVE' && ! $u->isAdminAccount()
            && ($u->baseRole() === 'kitchen' || $u->jobRoleOrLegacy() === 'Kitchen');
    }

    private function people(): Collection
    {
        return User::whereIn('role', ['teacher', 'admin'])
            ->orderByRaw("case when role = 'teacher' then 0 else 1 end")
            ->orderBy('name')
            ->get();
    }

    /**
     * Where each person stands this minute, for the dot beside their name.
     *
     * In, worked earlier, late (the shift has started and they have not),
     * due later, or off — read from the clock and today's shift.
     *
     * @return array<int, array{key:string,dot:string,text:string,tone:string}>
     */
    private function statusesFor(Collection $people): array
    {
        $today = today()->toDateString();
        $now = now()->hour * 60 + now()->minute;
        $shifts = StaffShift::live()->whereDate('shift_date', $today)->orderBy('starts_at')->get()->groupBy('user_id');
        $off = StaffTimeOff::onDate($today)->orderByDesc('id')->get()->keyBy('user_id');

        $out = [];

        foreach ($people as $person) {
            $day = $this->clock->day($person->id, $today);
            $shift = $shifts->get($person->id)?->first();
            $change = $off->get($person->id);

            // Clocked out with a later shift still to come is due back, not
            // done — the same reading as Staff attendance's Live list.
            $later = $day['first_in'] !== null && ! $day['open']
                ? $shifts->get($person->id)?->first(fn (StaffShift $s) => $s->starts_at > (int) $day['last_out'])
                : null;

            $out[$person->id] = match (true) {
                $day['open'] => ['key' => 'in', 'dot' => '#10b981', 'text' => 'In since '.Carbon::today()->addMinutes((int) $day['first_in'])->format('g:i A'), 'tone' => 'ok', 'since' => Carbon::today()->addMinutes((int) $day['first_in'])->format('g:i A')],
                $later !== null && $later->isLateAt($now, PaidHours::lateGrace()) => ['key' => 'late', 'dot' => '#f43f5e', 'text' => 'Late · not back yet', 'tone' => 'bad'],
                $later !== null => ['key' => 'due', 'dot' => '#cfd3de', 'text' => 'Due back '.StaffRule::formatTime($later->starts_at), 'tone' => 'mut'],
                $day['first_in'] !== null => ['key' => 'done', 'dot' => '#5b8fd6', 'text' => 'Done for today', 'tone' => 'info'],
                $change?->kind === 'all' => ['key' => 'off', 'dot' => '#e7e9f0', 'text' => 'Off today · '.strtolower($change->reasonLabel()), 'tone' => 'mut'],
                $shift === null => ['key' => 'off', 'dot' => '#e7e9f0', 'text' => $person->isOffSchedule() ? 'Not on the schedule' : 'Off today', 'tone' => 'mut'],
                default => (function () use ($shift, $change, $now) {
                    $start = $shift->starts_at;
                    if ($change && in_array($change->kind, ['until', 'window'], true) && $change->from_minute !== null) {
                        $start = max($start, $change->from_minute);
                    }

                    // Late from the later of the start and the publish (StaffShift::lateFrom).
                    $from = $shift->lateFrom();

                    return $from !== null && $now > max($start, $from) + PaidHours::lateGrace()
                        ? ['key' => 'late', 'dot' => '#f43f5e', 'text' => 'Late · not in yet', 'tone' => 'bad']
                        : ['key' => 'due', 'dot' => '#cfd3de', 'text' => 'Due '.StaffRule::formatTime($start), 'tone' => 'mut'];
                })(),
            };
        }

        return $out;
    }

    /* ---- Attendance tab ---- */

    /**
     * A range of days, one row each: what was scheduled, what the clock
     * recorded, and whether the two agree.
     *
     * @return array{range:string,from:string,to:string,rows:array,days:int,hours:string,sched:string,late:int,fix:int}
     */
    private function attendance(User $staff, Request $request): array
    {
        $range = $request->input('range', 'this');
        $today = today();
        $monday = $today->copy()->startOfWeek(Carbon::MONDAY);

        [$from, $to] = match ($range) {
            'last' => [$monday->copy()->subWeek(), $monday->copy()->subDay()],
            'two' => [$monday->copy()->subWeek(), $monday->copy()->addDays(6)],
            'month' => [$today->copy()->startOfMonth(), $today->copy()->endOfMonth()],
            'custom' => [Carbon::parse($request->input('from', $monday->toDateString())), Carbon::parse($request->input('to', $today->toDateString()))],
            default => [$monday, $monday->copy()->addDays(6)],
        };
        $range = in_array($range, ['last', 'this', 'two', 'month', 'custom'], true) ? $range : 'this';

        $days = config('daycare.days');
        $shifts = StaffShift::live()->where('user_id', $staff->id)->whereBetween('shift_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('starts_at')->get()->groupBy(fn (StaffShift $s) => $s->shift_date->toDateString());
        $changes = StaffTimeOff::byUserAndDate($from->toDateString(), $to->toDateString())[$staff->id] ?? [];

        $rows = [];
        $worked = 0;
        $minutes = 0;
        $scheduled = 0;
        $late = 0;
        $fix = 0;
        $now = now()->hour * 60 + now()->minute;

        for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
            if (! in_array(strtoupper($date->format('D')), $days, true)) {
                continue;
            }

            $key = $date->toDateString();
            $shift = $shifts->get($key)?->first();
            $change = $changes[$key] ?? null;
            $window = $shift ? ['start' => $shift->starts_at, 'end' => $shift->ends_at] : null;
            if ($change && $shift) {
                $window = $change->applyTo($window);
            }
            $day = $this->clock->day($staff->id, $key);
            $hasPunches = $day['first_in'] !== null || $day['punches']->isNotEmpty();

            $row = [
                'date' => $key,
                'day' => $date->format('D M j'),
                'room' => $shift?->classroom ?: '—',
                'sched' => $window ? StaffRule::formatTime($window['start']).' – '.StaffRule::formatTime($window['end']) : ($change?->kind === 'all' ? 'Off · '.strtolower($change->reasonLabel()) : 'Not scheduled'),
                'in' => '—', 'out' => '—', 'hrs' => '—', 'status' => 'Off', 'tone' => 'mut', 'action' => null,
            ];

            if ($window !== null && $date->lte($today)) {
                $scheduled += $window['end'] - $window['start'];
            }

            if ($date->gt($today)) {
                $row['status'] = $window ? ($date->isTomorrow() ? 'Tomorrow' : 'Upcoming') : 'Off';
                $rows[] = $row;

                continue;
            }

            if ($date->isSameDay($today) && ($day['open'] || ! $hasPunches)) {
                if ($day['open']) {
                    $row['in'] = Carbon::today()->addMinutes((int) $day['first_in'])->format('g:i A');
                    $row['status'] = 'Today · on shift';
                    $row['tone'] = 'info';
                } elseif ($window && $shift->lateFrom() !== null && $now > max($window['start'], $shift->lateFrom()) + PaidHours::lateGrace()) {
                    $row['status'] = 'Late · not in';
                    $row['tone'] = 'bad';
                } else {
                    $row['status'] = $window ? 'Today' : 'Off';
                    $row['tone'] = $window ? 'info' : 'mut';
                }
                $rows[] = $row;

                continue;
            }

            if (! $hasPunches) {
                if ($window) {
                    $row['status'] = 'Forgot to clock in';
                    $row['tone'] = 'bad';
                    $row['action'] = 'fix';
                    $fix++;
                }
                $rows[] = $row;

                continue;
            }

            $worked++;
            $row['in'] = $day['first_in'] !== null ? Carbon::today()->addMinutes((int) $day['first_in'])->format('g:i A') : 'Missing';

            if ($day['open'] || $day['broken']) {
                $row['out'] = $day['last_out'] !== null ? Carbon::today()->addMinutes((int) $day['last_out'])->format('g:i A') : 'Missing';
                $row['status'] = $day['first_in'] === null ? 'Forgot to clock in' : 'No clock-out';
                $row['tone'] = 'bad';
                $row['action'] = 'fix';
                $fix++;
                $rows[] = $row;

                continue;
            }

            $row['out'] = $day['last_out'] !== null ? Carbon::today()->addMinutes((int) $day['last_out'])->format('g:i A') : '—';
            $row['hrs'] = $this->duration((int) $day['worked']);
            $minutes += (int) $day['worked'];

            $lateFrom = $shift?->lateFrom();
            $lateBy = $window && $day['first_in'] !== null && $lateFrom !== null ? $day['first_in'] - max($window['start'], $lateFrom) : 0;
            if ($lateBy > PaidHours::lateGrace()) {
                $late++;
                $row['status'] = 'Late '.$lateBy.' min';
                $row['tone'] = 'warn';
                $row['action'] = 'edit';
            } else {
                $row['status'] = $window ? 'On time' : 'Worked';
                $row['tone'] = 'ok';
            }

            $rows[] = $row;
        }

        return [
            'range' => $range,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'rows' => $rows,
            'days' => $worked,
            'hours' => $this->duration($minutes),
            'sched' => round($scheduled / 60).'h',
            'late' => $late,
            'fix' => $fix,
        ];
    }

    /** The link that puts a day right: the timesheet's day page. */
    public static function fixUrl(User $staff, string $date): string
    {
        return route('timesheets.day', [TimesheetPeriod::forDate($date), $staff, $date]);
    }

    /* ---- Time off tab ---- */

    /**
     * @return array{upcoming:Collection,past:Collection,pastTotals:array,shifts:array,year:int}
     */
    private function timeOff(User $staff): array
    {
        $today = today();
        $all = $staff->timeOff()->orderBy('date')->orderBy('id')->get();

        $upcoming = $all->filter(fn (StaffTimeOff $o) => $o->isUpcoming())->values();
        $past = $all->filter(fn (StaffTimeOff $o) => ! $o->isUpcoming() && $o->date->year === $today->year)->sortByDesc('date')->values();

        $totals = [];
        foreach ($past as $entry) {
            $totals[$entry->reason] = ($totals[$entry->reason] ?? 0) + 1;
        }

        // The shift behind each upcoming entry, for its impact line, and the
        // next six weeks of them for the form's preview.
        $shifts = [];
        for ($date = $today->copy(); $date->lte($today->copy()->addWeeks(6)); $date->addDay()) {
            $shifts[$date->toDateString()] = $this->shiftOn($staff, $date);
        }

        $upcoming->each(function (StaffTimeOff $entry) use ($staff, $shifts) {
            $shift = $shifts[$entry->date->toDateString()] ?? $this->shiftOn($staff, $entry->date);
            $entry->impact = $entry->impactOn($shift, $staff->firstName());
        });

        return [
            'upcoming' => $upcoming,
            'past' => $past,
            'pastTotals' => $totals,
            'shifts' => $shifts,
            'year' => $today->year,
        ];
    }

    /**
     * What the Schedule says about a person on a date, and which schedule
     * said it.
     *
     *   null                       the week has no schedule at all — nothing
     *                              to compare with, so no line is shown
     *   ['start' => null, …]       the week is scheduled and they have no
     *                              shift that day
     *   ['start' => int, …]        their shift that day
     *
     * 'schedule' names the source: "draft schedule" (generated, not yet
     * published), "published schedule", or "schedule entered by hand" for a week
     * with shifts but no generated roster.
     *
     * Only ever the real Schedule. It used to fall back to what the
     * person's rules would give them, which invented a shift for someone
     * who was off all week (QA round 5, B-27: "Scheduled 7:30–8:30 AM in
     * Infant" for Teacher Tess, off every day of a draft week — live()
     * leaves drafts out, so the draft's "off" was never seen).
     *
     * @return array{start:?int,end:?int,room:?string,schedule:string}|null
     */
    private function shiftOn(User $staff, Carbon $date): ?array
    {
        $weekStart = StaffScheduleWeek::startOf($date);
        $week = StaffScheduleWeek::whereDate('week_start', $weekStart)->first();
        $generated = $week !== null && $week->generated_at !== null;

        if (! $generated && ! StaffShift::whereDate('week_start', $weekStart)->exists()) {
            return null;
        }

        $schedule = ! $generated ? 'schedule entered by hand' : ($week->published_at === null ? 'draft schedule' : 'published schedule');
        $shift = StaffShift::where('user_id', $staff->id)->whereDate('shift_date', $date->toDateString())->orderBy('starts_at')->first();

        return $shift
            ? ['start' => $shift->starts_at, 'end' => $shift->ends_at, 'room' => $shift->classroom, 'schedule' => $schedule]
            : ['start' => null, 'end' => null, 'room' => null, 'schedule' => $schedule];
    }

    private function timeOffData(Request $request): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(StaffTimeOff::KINDS))],
            'date' => ['required', 'date'],
            'until' => ['nullable', 'date', 'after_or_equal:date'],
            'from' => ['nullable', 'date_format:H:i'],
            'to' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', Rule::in(array_keys(StaffTimeOff::REASONS))],
            'paid' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            // Not the framework's "must be a date after or equal to date" (QA, 22 Dec 2026).
            'until.after_or_equal' => 'The last day has to be on or after the first day.',
        ]);

        $kind = $data['kind'];
        $from = in_array($kind, ['until', 'window', 'extra'], true) ? StaffRule::toMinutes($data['from'] ?? null) : null;
        $to = in_array($kind, ['leave', 'window', 'extra'], true) ? StaffRule::toMinutes($data['to'] ?? null) : null;

        $errors = [];
        if (in_array($kind, ['until', 'window', 'extra'], true) && $from === null) {
            $errors['from'] = ['Say when.'];
        }
        if (in_array($kind, ['leave', 'window', 'extra'], true) && $to === null) {
            $errors['to'] = ['Say when.'];
        }
        if ($from !== null && $to !== null && $to <= $from) {
            $errors['to'] = ['The end has to be after the start.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'kind' => $kind,
            'date' => Carbon::parse($data['date'])->toDateString(),
            'until' => filled($data['until'] ?? null) && ! Carbon::parse($data['until'])->isSameDay(Carbon::parse($data['date'])) ? Carbon::parse($data['until'])->toDateString() : null,
            'from_minute' => $from,
            'to_minute' => $to,
            'reason' => $kind === 'extra' ? 'extra' : $data['reason'],
            'paid' => $kind !== 'extra' && $request->boolean('paid'),
            'note' => $data['note'] ?? null,
        ];
    }

    /* ---- helpers ---- */

    /** The times a rule may be set to, as H:i => "7:00 AM" (see teachers.show). */
    private function clockTimes(): Collection
    {
        return collect(range(config('daycare.open'), config('daycare.close'), config('daycare.time_step', 30)))
            ->mapWithKeys(fn (int $minutes) => [
                sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60) => Carbon::today()->addMinutes($minutes)->format('g:i A'),
            ]);
    }

    private function duration(int $minutes): string
    {
        return intdiv($minutes, 60).'h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).'m';
    }

    private function csv(array $rows, string $name)
    {
        $out = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($out, $row);
        }
        rewind($out);
        $body = stream_get_contents($out);
        fclose($out);

        return response($body, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
