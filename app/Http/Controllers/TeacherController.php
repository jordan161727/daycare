<?php

namespace App\Http\Controllers;

use App\Mail\TeacherWelcomeMail;
use App\Models\Child;
use App\Models\Classroom;
use App\Models\StaffRule;
use App\Models\TimePunch;
use App\Models\User;
use App\Services\ClassroomAssignment;
use App\Services\LoginTypes;
use App\Services\TemporaryPassword;
use App\Services\TimeClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class TeacherController extends Controller
{
    public function index(Request $request, TimeClock $clock)
    {
        $role = trim((string) $request->input('role'));
        $classroom = trim((string) $request->input('classroom'));
        $status = trim((string) $request->input('status'));
        $perPage = (int) $request->input('per_page', 10);

        abort_unless(in_array($perPage, [10, 25, 50, 100], true), 404);
        abort_unless(in_array($status, ['', 'in', 'out'], true), 404);

        $teachers = User::where('role', 'teacher')
            ->when($role !== '', fn ($query) => $query->jobRoleIs($role))
            ->when($classroom !== '', fn ($query) => $query->where('classroom', $classroom))
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();

        $today = today()->toDateString();

        $teachers->getCollection()->transform(function (User $teacher) use ($clock, $today) {
            $teacher->students_count = Child::notArchived()->whereIn('classroom', $teacher->assignedClassrooms())->count();

            /*
             * Where they stand right now, and what they last did.
             *
             * Three states, not two: somebody who has not punched at all today
             * is a different fact from somebody who has gone home, and at nine
             * in the morning it is the one a director acts on. Collapsing them
             * into "Out" would hide the person who never arrived.
             */
            $day = $clock->day($teacher->id, $today);

            $teacher->clock_state = $day['first_in'] === null
                ? 'not_in'
                : ($day['open'] ? 'in' : 'out');

            $last = TimePunch::live()
                ->where('user_id', $teacher->id)
                ->orderByDesc('punched_at')
                ->first();

            $teacher->last_activity = $last === null ? null : [
                'type' => $last->type,
                'at' => $last->punched_at,
            ];

            return $teacher;
        });

        // Filtered after the page is built, because the state is worked out
        // from punches rather than held on the row — there is nothing for SQL
        // to filter on. A centre has tens of staff, not thousands.
        if ($status !== '') {
            $teachers->setCollection(
                $teachers->getCollection()->where('clock_state', $status)->values()
            );
        }

        return view('teachers.index', [
            'teachers' => $teachers,
            'role' => $role,
            'classroom' => $classroom,
            'status' => $status,
            'perPage' => $perPage,
            'roles' => User::jobRolesAmong(User::where('role', 'teacher')->get()),
            'classrooms' => ClassroomAssignment::rooms(),
        ]);
    }

    /** The staff list as a spreadsheet, carrying the filters with it. */
    /**
     * The staff record: employment details and every scheduling rule on it.
     *
     * Rules live here rather than on their own screen because they are only
     * ever read in the context of one person — "why is Grace never on Friday
     * afternoons" is a question about Grace, not about the rule table.
     */
    public function show(User $teacher)
    {
        abort_unless($teacher->role === 'teacher', 404);

        $teacher->load('staffRules');

        return view('teachers.show', [
            'teacher' => $teacher,
            'rules' => $teacher->staffRules->sortByDesc(fn ($rule) => $rule->isHard())->values(),
            'colleagues' => User::teachers()->whereKeyNot($teacher->getKey())->pluck('name'),
            'rooms' => ClassroomAssignment::rooms(),
            // Whether the card just issued is still printable. The code behind
            // it is hashed on the way in and cannot be read back, so the image
            // exists only for the few minutes after issuing — see
            // StaffCardController.
            'cardReady' => StaffCardController::pendingFor($teacher),
        ]);
    }

    public function create()
    {
        // Every staff name on file, for the form's "already on the team" hint while typing (QA B-08).
        $sameNames = User::query()->whereIn('role', ['teacher', 'admin'])->get(['id', 'name', 'classroom', 'job_role', 'email'])
            ->mapWithKeys(fn (User $u) => [mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $u->name))) => $this->staffSummary($u)])
            ->all();

        return view('teachers.create', ['teacher' => new User(), 'classrooms' => $this->classrooms(), 'sameNames' => $sameNames]);
    }

    /**
     * Open a staff account.
     *
     * The usual path is that nobody types a password: one is generated, mailed
     * to the teacher, and marked as needing replacement at first sign-in — so
     * the password guarding the account is never one the director knows. A
     * director who would rather hand the password over in person can still
     * type one, and then no email is sent.
     */
    public function store(Request $request)
    {
        $data = $this->validatedData($request);

        // QA round 7, B-08: two "Beth Jones" on the team. Same names are
        // allowed — two people can share one — but the director is asked
        // first, so a double-click or a re-entry doesn't open a second
        // account by accident. Ticking "a different person" saves.
        if (! $request->boolean('confirm_same_name') && ($twin = $this->sameNameStaff($data['name']))) {
            return back()->withInput($request->except(['password', 'password_confirmation']))->withErrors([
                'same_name' => "There's already a {$twin->name} on the team ({$this->staffSummary($twin)}). Tick below if this is a different person.",
            ]);
        }

        $loginType = $this->pullLoginType($data);
        $temporary = null;

        if (! isset($data['password'])) {
            $temporary = TemporaryPassword::generate();
            $data['password'] = Hash::make($temporary);
            $data['must_change_password'] = true;
        }

        // The Role decides access (Jordan, 23 Dec 2026); older forms send boxes.
        // One transaction, so a Role that is refused leaves no account behind.
        $teacher = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $request, $loginType) {
            $teacher = User::create($data);
            if ($request->boolean('access_from_role')) {
                \App\Services\StaffRoles::applyJobRole($teacher, $teacher->job_role, $request->user());
            } else {
                \App\Services\StaffRoles::applyForm($teacher, $request, $loginType, $request->user());
            }

            return $teacher;
        });

        // Land on the new person's page in the Staff module (the sidebar's
        // Staff), not the older roster at /teachers — 26 Oct 2026.
        if ($temporary === null) {
            return redirect()->route('staff.show', $teacher)->with('success', 'Teacher account created successfully.');
        }

        try {
            Mail::to($teacher->email)->send(new TeacherWelcomeMail($teacher, $temporary));
        } catch (\Throwable $e) {
            // The account exists either way, so the director needs the password
            // in front of them rather than a dead end — they can read it out and
            // the teacher still has to replace it on the way in.
            report($e);

            return redirect()->route('staff.show', $teacher)
                ->with('error', "Account created, but the email to {$teacher->email} could not be sent. Temporary password: {$temporary}");
        }

        return redirect()->route('staff.show', $teacher)
            ->with('success', "Teacher account created. A temporary password has been emailed to {$teacher->email}.");
    }

    public function edit(User $teacher)
    {
        abort_unless($teacher->role === 'teacher', 404);

        return view('teachers.edit', ['teacher' => $teacher, 'classrooms' => $this->classrooms()]);
    }

    public function update(Request $request, User $teacher)
    {
        abort_unless($teacher->role === 'teacher', 404);
        $data = $this->validatedData($request, $teacher);
        $loginType = $this->pullLoginType($data);
        \Illuminate\Support\Facades\DB::transaction(function () use ($teacher, $data, $loginType, $request) {
            $teacher->update($data);
            if ($request->boolean('access_from_role')) {
                \App\Services\StaffRoles::applyJobRole($teacher, $teacher->job_role, $request->user(), $request->boolean('confirm_remove_admin'));
            } else {
                \App\Services\StaffRoles::applyForm($teacher, $request, $loginType, $request->user(), $request->boolean('confirm_remove_admin'));
            }
        });

        return redirect()->route('staff.show', $teacher)->with('success', 'Teacher account updated successfully.');
    }

    public function destroy(User $teacher)
    {
        abort_unless($teacher->role === 'teacher', 404);
        $teacher->delete();

        return redirect()->route('staff.index')->with('success', 'Teacher account deleted successfully.');
    }

    /** A staff account already named this, spaces and case ignored, or null. */
    private function sameNameStaff(string $name): ?User
    {
        $name = mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)));

        return User::query()
            ->whereIn('role', ['teacher', 'admin'])
            ->get(['id', 'name', 'classroom', 'job_role', 'email'])
            ->first(fn (User $u) => mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $u->name))) === $name);
    }

    /** "S-0057 · PreK · Assistant · beth@…", so the director can tell who's meant. */
    private function staffSummary(User $u): string
    {
        return collect([$u->staffId(), $u->classroom, $u->job_role, $u->email])->filter()->implode(' · ');
    }

    private function classrooms()
    {
        return ClassroomAssignment::inOrder(
            Classroom::query()->pluck('name')
                ->merge(Child::query()->whereNotNull('classroom')->where('classroom', '!=', '')->distinct()->pluck('classroom'))
        );
    }

    private function validatedData(Request $request, ?User $teacher = null): array
    {
        // Blank is fine everywhere except a new account the director has chosen
        // to set the password on themselves — there, an empty box is a slip,
        // not a request for a generated one.
        $settingByHand = ! $teacher && ! $request->boolean('send_invite');

        // Twelve characters at least, checked here and not only in the
        // browser (QA #43, 12 Nov 2026).
        // The shared rule (App\Support\NewPassword) — the same as every other
        // form that sets a password.
        $passwordRules = \App\Support\NewPassword::rules($teacher, $settingByHand);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($teacher)],
            'classrooms' => ['nullable', 'array'],
            'classrooms.*' => ['string', 'max:255'],
            'password' => $passwordRules,

            // Employment side. All optional — a teacher account is useful the
            // moment it can log in, and the scheduler falls back to sensible
            // defaults for anything left blank.
            'employment' => ['nullable', Rule::in(StaffRule::EMPLOYMENT)],
            'job_role' => ['nullable', Rule::in(User::JOB_ROLES)],
            // What they sign in as. Director makes an admin, so only the
            // owner may choose it — refused here, before anything is saved.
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
            'department_id' => ['nullable', 'exists:departments,id'],
            'title' => ['nullable', Rule::in(ClassroomAssignment::rooms())],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'emergency_contact' => ['nullable', 'string', 'max:255'],
            'emergency_phone' => ['nullable', 'string', 'max:40'],
            'start_date' => ['nullable', 'date'],
            'dob' => ['nullable', 'date', 'before:today'],
            'transport' => ['nullable', 'string', 'max:255'],
            'aspire_id' => ['nullable', 'string', 'max:40'],
            'direct_deposit' => ['nullable', 'boolean'],
            'pay_rate' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'evaluation_score' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'staff_notes' => ['nullable', 'string', 'max:2000'],
        ], \App\Support\NewPassword::messages());

        $data['direct_deposit'] = $request->boolean('direct_deposit');

        // Pay is the director's alone (see User::canSeePay); anyone else's
        // save leaves it as it was.
        if (! $request->user()->can('view-pay')) {
            unset($data['pay_rate'], $data['direct_deposit']);
        }

        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        } else {
            $data['password'] = Hash::make($data['password']);
        }

        $data['role'] = 'teacher';
        $data['classrooms'] = $this->normalizeAssignedClassrooms($data['classrooms'] ?? []);
        $data['classroom'] = $data['classrooms'][0] ?? null;

        return $data;
    }

    /** The login type is applied after the save (LoginTypes), never mass-assigned. */
    private function pullLoginType(array &$data): ?string
    {
        $type = $data['login_type'] ?? null;
        unset($data['login_type'], $data['allowed_roles'], $data['classroom_teacher']);

        return $type;
    }

    private function normalizeAssignedClassrooms(array $classrooms): array
    {
        return array_values(array_filter(array_unique(array_map(static fn (string $value): string => trim($value), $classrooms))));
    }
}
