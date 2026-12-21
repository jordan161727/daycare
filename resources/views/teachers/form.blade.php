<form method="POST" action="{{ $action }}" class="glass-card rounded-2xl p-6 sm:p-8">
    @csrf
    @if($method !== 'POST') @method($method) @endif
    <div class="grid gap-5 sm:grid-cols-2">
        {{-- Add staff: a name already on the team is said while it is typed
             (QA, Dec 2026), as well as on Save, which still asks for the tick.
             The names come from TeacherController::create. --}}
        <div x-data="{ name: @js(old('name', $teacher->name) ?? ''), team: @js($sameNames ?? []), timer: null, match: '',
                       check() { clearTimeout(this.timer); this.timer = setTimeout(() => { const k = this.name.trim().replace(/\s+/g, ' ').toLowerCase(); this.match = (k && this.team[k]) || ''; }, 300); } }"
             x-init="check()">
        <label class="block"><span class="mb-2 block text-sm font-semibold">Name <span class="text-rose-500">*</span></span><input name="name" x-model="name" @input="check()" value="{{ old('name', $teacher->name) }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800" required><x-input-error :messages="$errors->get('name')" />
            <span x-show="match && ! @js($errors->has('same_name'))" x-cloak class="mt-1 block text-xs font-semibold text-amber-700 dark:text-amber-300" data-same-name-live x-text="'⚠ There’s already a ' + name.trim() + ' on the team (' + match + '). Check this is a different person.'"></span></label>
        </div>
        <label class="block"><span class="mb-2 block text-sm font-semibold">Email <span class="text-rose-500">*</span></span><input type="email" name="email" autocomplete="off" value="{{ old('email', $teacher->email) }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800" required><x-input-error :messages="$errors->get('email')" /></label>
        @if($errors->has('same_name') || old('confirm_same_name'))
        <div class="sm:col-span-2 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-400/40 dark:bg-amber-500/10 dark:text-amber-200" data-same-name-warning>
            @if($errors->has('same_name'))<p class="font-semibold">⚠ {{ $errors->first('same_name') }}</p>@endif
            <label class="mt-2 flex items-center gap-2"><input type="checkbox" name="confirm_same_name" value="1" @checked(old('confirm_same_name'))> Yes — this is a different person, add them anyway</label>
        </div>
        @endif
        {{-- What they work as (17 Dec 2026, App\Services\StaffRoles).
             Classroom teacher is the account's base: attendance, children
             and messages for their rooms. Chores, Kitchen and Director are
             the workspaces they may pick at sign-in (users.allowed_roles).
             Director makes an admin account, so only the director is
             offered it. --}}
        @php($canGrantDirector = \App\Services\LoginTypes::canGrantDirector(auth()->user()))
        @php($ticked = old('allowed_roles_sent') ? (array) old('allowed_roles', []) : ($teacher->exists ? $teacher->allowedRoles() : []))
        @php($classroomOn = old('allowed_roles_sent') ? (bool) old('classroom_teacher') : (! $teacher->exists || \App\Services\StaffRoles::isClassroomTeacher($teacher)))
        <div class="sm:col-span-2" data-allowed-roles><span class="mb-2 block text-sm font-semibold">Works as</span>
            <input type="hidden" name="allowed_roles_sent" value="1">
            <div class="flex flex-wrap gap-4 text-sm">
                <label class="inline-flex items-center gap-2"><input type="checkbox" name="classroom_teacher" value="1" data-classroom-box @checked($classroomOn)> Classroom teacher</label>
                @foreach(['chores' => 'Chores', 'kitchen' => 'Kitchen'] as $value => $label)
                    <label class="inline-flex items-center gap-2"><input type="checkbox" name="allowed_roles[]" value="{{ $value }}" @checked(in_array($value, $ticked, true))> {{ $label }}</label>
                @endforeach
                @if($canGrantDirector)
                    <input type="hidden" name="director_shown" value="1">
                    <label class="inline-flex items-center gap-2"><input type="checkbox" name="allowed_roles[]" value="director" data-director-box @checked(in_array('director', $ticked, true))> Director (admin access)</label>
                @endif
            </div>
            <span class="mt-1 block text-xs text-slate-500">
                <b>Chores</b>: the chores checklist, Teacher Attendance and the schedule.
                <b>Kitchen</b>: meals, allergies, fridge temperatures and stock.
                @if($canGrantDirector)<b>Director</b>: a full admin account; they move from Teachers to the Staff page as an admin.@endif
                With more than one, they choose today's at sign-in and can switch from the top bar. Every login keeps its own time clock, schedule and leave.
            </span>
            <x-input-error :messages="$errors->get('allowed_roles')" />
            <x-input-error :messages="$errors->get('allowed_roles.*')" />
            <x-input-error :messages="$errors->get('login_type')" /></div>
        <label class="block sm:col-span-2"><span class="mb-2 block text-sm font-semibold">Assigned classrooms</span><select name="classrooms[]" multiple class="h-40 w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800"><option value="">No classroom assigned</option>@foreach($classrooms as $classroom)<option value="{{ $classroom }}" @selected(in_array($classroom, old('classrooms', $teacher->assignedClassrooms()), true))>{{ $classroom }}</option>@endforeach</select><p class="mt-2 text-xs text-slate-500">Select one or more classrooms for this teacher.</p><x-input-error :messages="$errors->get('classrooms')" /></label>
        @if($teacher->exists)
        <label class="block"><span class="mb-2 block text-sm font-semibold">New password</span><input type="password" name="password" autocomplete="new-password" minlength="12" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800"><span class="mt-1 block text-xs text-slate-500">At least 12 characters, with letters and numbers. Leave blank to keep the current one.</span><x-input-error :messages="$errors->get('password')" /></label>
        <label class="block"><span class="mb-2 block text-sm font-semibold">Confirm password</span><input type="password" name="password_confirmation" autocomplete="new-password" minlength="12" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800"><x-input-error :messages="$errors->get('password_confirmation')" /></label>
        @else
        {{-- How the first password gets set. Emailing a generated one is the
             default because it is the only version where nobody but the teacher
             ever knows their password; the hidden field keeps the choice in old
             input so a failed validation does not silently flip it back. --}}
        {{-- Parked (Jordan, 26 Oct 2026): the "Email a temporary password"
             choice is off the form for now, so the director always types the
             first password. The hidden send_invite=0 keeps the controller on
             that path; flip the @if to true to bring the choice back. --}}
        <div class="sm:col-span-2" x-data="{ invite: false }">
            <input type="hidden" name="send_invite" value="0">
@if(false)
            <label class="flex items-start gap-3 rounded-xl border border-slate-200 bg-white/60 p-4 dark:border-white/10 dark:bg-night-800/60">
                <input type="checkbox" name="send_invite" value="1" x-model="invite" class="mt-0.5 h-4 w-4 rounded border-slate-300">
                <span>
                    <span class="block text-sm font-semibold">Email a temporary password</span>
                    <span class="mt-1 block text-xs text-slate-500">We send the teacher a one-time password and make them choose their own the first time they sign in. Leave this off to set the password yourself and hand it over in person.</span>
                </span>
            </label>
@endif

            <div class="grid gap-5 sm:grid-cols-2" x-show="! invite">
                <label class="block"><span class="mb-2 block text-sm font-semibold">Password <span class="text-rose-500">*</span></span><input type="password" name="password" autocomplete="new-password" minlength="12" :required="! invite" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800"><span class="mt-1 block text-xs text-slate-500">At least 12 characters, with letters and numbers.</span><x-input-error :messages="$errors->get('password')" /></label>
                <label class="block"><span class="mb-2 block text-sm font-semibold">Confirm password <span class="text-rose-500">*</span></span><input type="password" name="password_confirmation" autocomplete="new-password" minlength="12" :required="! invite" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800"><x-input-error :messages="$errors->get('password_confirmation')" /></label>
            </div>
        </div>
        @endif
    </div>
    {{-- Employment details. Optional to a one — an account is useful the moment
         it can log in, and the scheduler falls back to config defaults for
         anything left blank. Only the payroll name has to be exact, because a
         payslip page is matched on it. --}}
    <fieldset class="mt-8 border-t border-slate-100 pt-6 dark:border-white/10">
        <legend class="sr-only">Employment details</legend>
        <h2 class="text-sm font-semibold">Employment details</h2>
        <p class="mt-1 text-sm text-slate-500">Used by the staff scheduler and the payslip mailer. Everything here is optional.</p>

        <div class="mt-5 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            <label class="block"><span class="mb-2 block text-sm font-semibold">Employment type</span>
                <select name="employment" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                    <option value="">Not set</option>
                    @foreach(\App\Models\StaffRule::EMPLOYMENT as $type)
                        <option value="{{ $type }}" @selected(old('employment', \App\Models\StaffRule::employmentType($teacher->employment)) === $type)>{{ \App\Models\StaffRule::employmentLabel($type) }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-slate-500">Sets default weekly hours. Substitutes are only scheduled to cover a ratio gap.</p>
                <x-input-error :messages="$errors->get('employment')" /></label>

            {{-- The job, which is not the account. `role` decides which
                 screens somebody sees; this decides what a rota, a timesheet
                 and the staff list call them. --}}
            <label class="block"><span class="mb-2 block text-sm font-semibold">Role</span>
                <select name="job_role" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                    <option value="">Not set</option>
                    @foreach(\App\Models\User::JOB_ROLES as $option)
                        <option value="{{ $option }}" @selected(old('job_role', $teacher->jobRoleOrLegacy()) === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-slate-500">Shown on the staff list and the timesheets. Separate from the room below.</p>
                <x-input-error :messages="$errors->get('job_role')" /></label>

            {{-- The part of the centre, which is none of the three above:
                 Kitchen holds several jobs, and a cook and a dishwasher are one
                 department and two roles. Only offered where departments have
                 been set up — an empty dropdown is a question with no answer. --}}
            @php($departments = \App\Models\Department::orderBy('name')->get())
            @if($departments->isNotEmpty())
                <label class="block"><span class="mb-2 block text-sm font-semibold">Department</span>
                    <select name="department_id" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                        <option value="">Not set</option>
                        @foreach($departments as $option)
                            <option value="{{ $option->id }}" @selected((int) old('department_id', $teacher->department_id) === $option->id)>{{ $option->name }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-slate-500">What the hours reports total them under.</p>
                    <x-input-error :messages="$errors->get('department_id')" /></label>
            @endif

            <label class="block"><span class="mb-2 block text-sm font-semibold">Room they lead</span>
                <select name="title" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                    <option value="">Not set</option>
                    @foreach(\App\Services\ClassroomAssignment::rooms() as $room)
                        <option value="{{ $room }}" @selected(old('title', $teacher->title) === $room)>{{ $room }}</option>
                    @endforeach
                </select>
                <x-input-error :messages="$errors->get('title')" /></label>

            <label class="block"><span class="mb-2 block text-sm font-semibold">Legal name (payroll)</span>
                <input name="legal_name" value="{{ old('legal_name', $teacher->legal_name) }}" placeholder="{{ $teacher->name ?: 'Maria G. Santos' }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                <p class="mt-1 text-xs text-slate-500">The name printed on their payslip. Payslips are matched to people by this.</p>
                <x-input-error :messages="$errors->get('legal_name')" /></label>

            <label class="block"><span class="mb-2 block text-sm font-semibold">Phone</span>
                <input name="phone" value="{{ old('phone', $teacher->phone) }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                <x-input-error :messages="$errors->get('phone')" /></label>

            <label class="block"><span class="mb-2 block text-sm font-semibold">Emergency contact</span>
                <input name="emergency_contact" value="{{ old('emergency_contact', $teacher->emergency_contact) }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                <x-input-error :messages="$errors->get('emergency_contact')" /></label>

            <label class="block"><span class="mb-2 block text-sm font-semibold">Emergency phone</span>
                <input name="emergency_phone" value="{{ old('emergency_phone', $teacher->emergency_phone) }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                <x-input-error :messages="$errors->get('emergency_phone')" /></label>

            <label class="block"><span class="mb-2 block text-sm font-semibold">Start date</span>
                <input type="date" name="start_date" value="{{ old('start_date', $teacher->start_date?->toDateString()) }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                <x-input-error :messages="$errors->get('start_date')" /></label>

            <label class="block"><span class="mb-2 block text-sm font-semibold">Date of birth</span>
                <input type="date" name="dob" value="{{ old('dob', $teacher->dob?->toDateString()) }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                <x-input-error :messages="$errors->get('dob')" /></label>

            <label class="block"><span class="mb-2 block text-sm font-semibold">Transport</span>
                <input name="transport" value="{{ old('transport', $teacher->transport) }}" placeholder="Own car, bus, walks…" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                <x-input-error :messages="$errors->get('transport')" /></label>

            <label class="block"><span class="mb-2 block text-sm font-semibold">ASPIRE ID</span>
                <input name="aspire_id" value="{{ old('aspire_id', $teacher->aspire_id) }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                <x-input-error :messages="$errors->get('aspire_id')" /></label>

            @if(auth()->user()->can('view-pay'))
            <label class="block"><span class="mb-2 block text-sm font-semibold">Pay rate ($ / hour)</span>
                <input type="number" step="0.01" min="0" name="pay_rate" value="{{ old('pay_rate', $teacher->pay_rate) }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                <x-input-error :messages="$errors->get('pay_rate')" /></label>
            @endif

            <label class="block"><span class="mb-2 block text-sm font-semibold">Latest evaluation (0–5)</span>
                <input type="number" step="0.1" min="0" max="5" name="evaluation_score" value="{{ old('evaluation_score', $teacher->evaluation_score) }}" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">
                <x-input-error :messages="$errors->get('evaluation_score')" /></label>

            @if(auth()->user()->can('view-pay'))
            <label class="flex items-center gap-3 sm:col-span-2 lg:col-span-3">
                <input type="hidden" name="direct_deposit" value="0">
                <input type="checkbox" name="direct_deposit" value="1" @checked(old('direct_deposit', $teacher->direct_deposit)) class="h-4 w-4 rounded border-slate-300">
                <span class="text-sm font-semibold">On direct deposit</span></label>
            @endif

            <label class="block sm:col-span-2 lg:col-span-3"><span class="mb-2 block text-sm font-semibold">Notes</span>
                <textarea name="staff_notes" rows="3" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm dark:border-white/10 dark:bg-slate-800">{{ old('staff_notes', $teacher->staff_notes) }}</textarea>
                <x-input-error :messages="$errors->get('staff_notes')" /></label>
        </div>
    </fieldset>

    <div class="mt-8 flex flex-wrap justify-end gap-3"><a href="{{ route('staff.index') }}" class="rounded-xl px-5 py-3 text-sm font-semibold text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800">Cancel</a><button class="rounded-xl bg-indigo-600 px-5 py-3 text-sm font-semibold text-white shadow-lg shadow-indigo-500/25 hover:bg-indigo-700">{{ $submit }}</button></div>
</form>
