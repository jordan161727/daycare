<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'emergency_contact',
        'emergency_phone',
        'dob',
        'transport',
        'avatar_path',
        'password',
        'must_change_password',
        'temp_password_expires_at',
        'password_changed_at',
        'role',
        'job_role',
        'department_id',
        'classroom',
        'classrooms',
        'name_format',
        'employment',
        'title',
        'legal_name',
        'start_date',
        'aspire_id',
        // The teacher form validates and posts these, so they have to be
        // assignable or an admin's pay rate is dropped on the way in and
        // payroll then has no rate to work an estimated gross out of. Every
        // route that writes them is behind role:admin.
        'direct_deposit',
        'pay_rate',
        'evaluation_score',
        'staff_notes',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // The clock's own credentials, which no screen ever needs.
        'card_index', 'card_hash', 'kiosk_pin_index', 'kiosk_pin_hash',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'temp_password_expires_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'classrooms' => 'array',
            // The workspaces this person may pick (App\Services\StaffRoles).
            'allowed_roles' => 'array',
            'dob' => 'date:Y-m-d',
            'start_date' => 'date:Y-m-d',
            'direct_deposit' => 'boolean',
            'can_view_pay' => 'boolean',
            // Decimal rather than float: MySQL hands a DECIMAL column back as
            // '15.50' and SQLite as 15.5, and a pay rate that loses its second
            // place on one driver and keeps it on the other is a payslip that
            // reads differently depending on where it was printed. Readers that
            // do arithmetic on it already cast at the point they use it.
            'pay_rate' => 'decimal:2',
            'evaluation_score' => 'decimal:1',
            'card_issued_at' => 'datetime',
            'kiosk_locked_until' => 'datetime',
            'kiosk_failed_attempts' => 'integer',
        ];
    }

    /**
     * Still signing in with a password somebody else chose for them.
     *
     * Read by the middleware that pins such an account to the change form: the
     * login works, but nothing else does until they have picked their own.
     */
    public function mustChangePassword(): bool
    {
        return (bool) $this->must_change_password;
    }

    /**
     * Holding an emailed temporary password that is past its date.
     *
     * Only while it is still the password they sign in with: once they have
     * chosen their own, the date means nothing.
     */
    /**
     * Signs the account out wherever it is signed in, after its password
     * changed hands.
     *
     * Only possible where sessions are rows in the database; with file
     * sessions there is no index from a user to their sessions, and rotating
     * remember_token (which the callers do) is as far as it goes.
     */
    public function endSessions(): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        \Illuminate\Support\Facades\DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $this->id)
            ->delete();
    }

    public function temporaryPasswordExpired(): bool
    {
        return $this->mustChangePassword()
            && $this->temp_password_expires_at !== null
            && $this->temp_password_expires_at->isPast();
    }

    /** Every scheduling constraint on this person. */
    public function staffRules()
    {
        return $this->hasMany(StaffRule::class);
    }

    public function shifts()
    {
        return $this->hasMany(StaffShift::class);
    }

    /** Every time-off request they have made, decided or not. */
    public function leaveRequests()
    {
        return $this->hasMany(LeaveRequest::class);
    }

    /** The director's one-off changes to their days (Phase 5 Staff → Time off). */
    public function timeOff()
    {
        return $this->hasMany(StaffTimeOff::class);
    }

    /** "FT", "PT flex", "Substitute" — the employment type as the Staff page says it. */
    public function employmentLabel(): string
    {
        return StaffRule::employmentLabel($this->employment);
    }

    /**
     * Whether this account may clock in at the front-desk clock or a room
     * tablet (QA B-26, 16 Dec 2026): staff (a director or a teacher) whose
     * employment is not Inactive. Anyone else's card or PIN is refused.
     */
    public function canClockIn(): bool
    {
        return in_array($this->role, ['admin', 'teacher'], true) && $this->employment !== 'INACTIVE';
    }

    /**
     * Whether Forgot password? may email this account a link: staff (a
     * director or a teacher, Kitchen and Chores included) whose employment
     * is not Inactive. Everyone else gets the same answer and no email.
     */
    public function canResetPassword(): bool
    {
        return in_array($this->role, ['admin', 'teacher'], true) && $this->employment !== 'INACTIVE';
    }

    /**
     * A staff account set to Inactive (QA, 22 Dec 2026): no sign-in, no
     * kiosk PIN, and any open session is ended. Only staff — a parent's
     * account has no employment and is never inactive this way.
     */
    public function isInactiveStaff(): bool
    {
        return in_array($this->attributes['role'] ?? null, ['admin', 'teacher'], true) && $this->employment === 'INACTIVE';
    }

    /**
     * Staff phones read like parents' (QA, 22 Dec 2026): ten digits as
     * (716) 555-0199, anything else as typed (Person::displayPhone). Display
     * only: what is stored stays as typed (QaPagesSeventeenNovTest).
     */
    protected function phone(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn ($value) => Person::displayPhone($value),
        );
    }

    protected function emergencyPhone(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn ($value) => Person::displayPhone($value),
        );
    }

    /**
     * On the books but not on the schedule: inactive, not a teaching job, or
     * a Kitchen or Chores login — they cannot open a room's register, so the
     * schedule must not count them in a room's ratio.
     */
    public function isOffSchedule(): bool
    {
        return $this->employment === 'INACTIVE'
            || $this->role !== 'teacher'
            || $this->isLimitedLogin()
            || in_array($this->jobRole(), ['Director', 'Cook', 'Kitchen', 'Administrator'], true);
    }

    /**
     * What an account signs in as (Jordan, 11 Dec 2026), as the Teachers form
     * offers it. Director is an admin account; Kitchen and Chores are teacher
     * accounts held to a few pages by LimitLoginType. Keyed by the value the
     * form sends.
     */
    public const LOGIN_TYPES = [
        'teacher' => 'Teacher',
        'kitchen' => 'Kitchen',
        'chores' => 'Chores',
        'director' => 'Director',
    ];

    /** The login types stored in users.login_type: the narrowed ones. */
    public const LIMITED_LOGIN_TYPES = ['kitchen', 'chores'];

    /** teacher, kitchen, chores, director — or office, for an admin who is not the director. */
    public function loginType(): string
    {
        if ($this->isAdmin()) {
            return $this->isOwner() ? 'director' : 'office';
        }

        return $this->isLimitedLogin() ? $this->login_type : 'teacher';
    }

    /**
     * Every role this person may work as, for the staff record's login line:
     * "Teacher, Chores, Director" (B-36). An office admin's Director reads
     * "Admin (office)".
     */
    public function rolesLabel(): string
    {
        return implode(', ', array_map(
            fn (string $role) => $role === 'director' && ! $this->isOwner() ? 'Admin (office)' : \App\Services\StaffRoles::label($role),
            $this->allowedRoles(),
        ));
    }

    public function loginTypeLabel(): string
    {
        return self::LOGIN_TYPES[$this->loginType()] ?? 'Admin';
    }

    /**
     * Only Kitchen or Chores: an account with neither the Teacher nor the
     * Director workspace (App\Services\StaffRoles), so no rooms of its own.
     */
    public function isLimitedLogin(): bool
    {
        return array_intersect($this->allowedRoles(), ['teacher', 'director']) === [];
    }

    /** @return array<int, string> the workspaces this person may pick */
    public function allowedRoles(): array
    {
        return \App\Services\StaffRoles::allowedFor($this);
    }

    /** The workspace this session is in, or null before one is picked. */
    public function activeRole(): ?string
    {
        return \App\Services\StaffRoles::active($this);
    }

    /** Where this person lands: their active workspace's page. */
    public function homeRoute(): string
    {
        return \App\Services\StaffRoles::home(\App\Services\StaffRoles::current($this));
    }

    /** Every movement on their leave balances. The balance is the sum. */
    public function leaveLedgerEntries()
    {
        return $this->hasMany(LeaveLedgerEntry::class);
    }

    /** Teachers, in the order the roster shows them. */
    public function scopeTeachers($query)
    {
        return $query->where('role', 'teacher')->orderBy('name');
    }

    /**
     * The name payroll prints, which is not always the name they go by.
     *
     * Falls back to the display name so a staff member with no legal name on
     * file can still be matched — imperfectly, but better than not at all.
     */
    public function payrollName(): string
    {
        return filled($this->legal_name) ? $this->legal_name : $this->name;
    }

    public function firstName(): string
    {
        return explode(' ', trim($this->name))[0];
    }

    /**
     * Weekly hours this person is owed.
     *
     * A REQUIRED_HOURS rule wins; a biweekly one is halved so the generator
     * only ever reasons about a single week. Without a rule, the employment
     * type's default from config applies.
     */
    public function weeklyHours(): float
    {
        $rule = $this->staffRules->firstWhere('rule_type', 'REQUIRED_HOURS');

        if ($rule && $rule->number) {
            return $rule->value_text === 'BIWEEKLY'
                ? (float) $rule->number / 2
                : (float) $rule->number;
        }

        return (float) (config('daycare.weekly_hours')[$this->employment] ?? 0);
    }

    public function isSubstitute(): bool
    {
        return $this->employment === 'SUB';
    }

    public function assignedClassrooms(): array
    {
        $classrooms = array_filter(array_merge(
            $this->classrooms ?? [],
            [$this->classroom ?? null]
        ));

        return array_values(array_unique($classrooms));
    }

    public function canAccessClassroom(?string $classroom): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return in_array($classroom, $this->assignedClassrooms(), true);
    }

    /**
     * The two ways a child's name is written, and what each is called on the
     * screen that offers the choice.
     *
     * Keyed by what goes in the column, so a stored value that is no longer
     * offered — a third format tried and dropped — falls back rather than
     * printing a name in a shape nothing here defines.
     */
    public const NAME_FORMATS = [
        'first_last' => 'John Smith',
        'last_first' => 'Smith, John',
    ];

    public const NAME_FORMAT_DEFAULT = 'first_last';

    /** The centre-wide setting's key (Settings → Children → Names, 27 Oct 2026). */
    public const NAME_FORMAT_SETTING = 'names.format';

    /**
     * How a child's name reads, always one of NAME_FORMATS.
     *
     * The centre's setting (Settings → Children) decides for everyone since
     * 27 Oct 2026 (Jordan: "move that into setting"); before that each
     * reader chose from the register's ⋯ menu, and that per-person column is
     * still honoured where the centre has not chosen.
     */
    public function nameFormat(): string
    {
        $centre = rescue(fn () => Setting::get(self::NAME_FORMAT_SETTING), null, false);

        if (is_string($centre) && array_key_exists($centre, self::NAME_FORMATS)) {
            return $centre;
        }

        return array_key_exists($this->name_format, self::NAME_FORMATS)
            ? $this->name_format
            : self::NAME_FORMAT_DEFAULT;
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /* ------------------------------------------- B-36: roles that add up */

    /**
     * The workspace this request works in when it is not Director — set by
     * App\Http\Middleware\RequireWorkspace for an admin who picked Teacher,
     * Chores or Kitchen today. Never stored: while it is set, `role` reads
     * "teacher", so every check in the app treats them as staff, but the
     * users.role column still says admin and a save writes admin back.
     */
    public ?string $workingAs = null;

    /** users.role, but "teacher" for an admin working as staff today. */
    protected function role(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(
            fn ($value) => $value === 'admin' && $this->workingAs !== null && $this->workingAs !== 'director' ? 'teacher' : $value,
        );
    }

    /** An admin account, whatever it is working as today (users.role as stored). */
    public function isAdminAccount(): bool
    {
        return ($this->attributes['role'] ?? null) === 'admin';
    }

    /** The bases an account can have under Director (users.base_role). */
    public const BASE_ROLES = ['teacher', 'chores', 'kitchen'];

    /**
     * What this person does when they are not being Director: teacher, chores
     * or kitchen (B-36, Dec 2026). For an account that is not an admin it is
     * the login type, as always. For an admin it is users.base_role, kept when
     * Director was given — null for a Director with nothing underneath.
     */
    public function baseRole(): ?string
    {
        if (! $this->isAdminAccount()) {
            return in_array($this->login_type, self::LIMITED_LOGIN_TYPES, true) ? $this->login_type : 'teacher';
        }

        return in_array($this->base_role ?? null, self::BASE_ROLES, true) ? $this->base_role : null;
    }
    /**
     * The director: an admin account whose job is Director.
     *
     * There is no separate role for it — directors and office admins share
     * "admin" — so the job title is what tells them apart.
     */
    public function isDirector(): bool
    {
        return $this->isAdmin() && ($this->login_type === 'director' || $this->job_role === 'Director');
    }

    /**
     * The owner: who Settings belongs to. The director, or an admin account
     * with no job title at all (the centre's own account, and every admin
     * made before job titles existed). An admin whose title names another
     * job — the office — is not.
     */
    public function isOwner(): bool
    {
        // A Director login (users.login_type, QA B-34, Dec 2026) whatever the
        // job on the record; or, for accounts made before that, an admin whose
        // job is Director or not set.
        return $this->isAdmin() && ($this->login_type === 'director' || blank($this->job_role) || $this->job_role === 'Director');
    }

    /**
     * Pay rates and direct deposit: for admin accounts that have been given
     * pay access (users.can_view_pay, granted by the owner on a staff
     * profile). Checked through the 'view-pay' gate.
     *
     * The flag replaced "the director alone"; its migration switched it on for
     * exactly those accounts. Should a database not have the column yet (a
     * deploy that has not migrated), the old rule still answers, so nobody
     * gains or loses access in between.
     */
    public function canSeePay(): bool
    {
        if (! $this->isAdmin()) {
            return false;
        }

        if (! self::hasPayAccessColumn()) {
            return $this->isDirector();
        }

        return (bool) $this->can_view_pay;
    }

    private static ?bool $payAccessColumn = null;

    private static function hasPayAccessColumn(): bool
    {
        return self::$payAccessColumn ??= (bool) rescue(
            fn () => \Illuminate\Support\Facades\Schema::hasColumn('users', 'can_view_pay'),
            false,
            false,
        );
    }

    /** Can switch pay access on and off for others: the owner. */
    public function canGrantPay(): bool
    {
        return $this->isOwner();
    }

    /**
     * Who can see pay, by name, for the line that says so to everyone else.
     *
     * @return list<string>
     */
    public static function payViewerNames(): array
    {
        return rescue(
            fn () => static::where('role', 'admin')->where('can_view_pay', true)->orderBy('name')->pluck('name')->all(),
            [],
            false,
        );
    }

    public function students()
    {
        return $this->hasMany(Child::class, 'classroom', 'classroom');
    }

    /**
     * Where the browser can fetch this user's photo, or null when they have
     * none and the initials badge should stand in for it.
     *
     * Built with asset() rather than the disk's own url(), which is pinned to
     * APP_URL: that hands a local browser the live site's address and the photo
     * comes back broken. asset() follows the host the page was served from.
     */
    public function getAvatarUrlAttribute(): ?string
    {
        if (blank($this->avatar_path) || ! Storage::disk('public')->exists($this->avatar_path)) {
            return null;
        }

        // A route rather than a path under public/storage: that is a symlink
        // the host has to allow, and on the staging server it did not — every
        // face answered 403. The route streams the file through PHP instead
        // (see AvatarController), and the stamp changes with the file so a
        // new upload is never shown from the browser's cache of the old one.
        return route('avatars.show', ['user' => $this, 'v' => substr(md5($this->avatar_path), 0, 8)]);
    }

    /**
     * The badge letters: two of them, and never the same as a colleague's.
     *
     * Lana is LA and LaQuora is LQ, not L and L. Worked out across the whole
     * team at once (see staffInitials()), so every screen that prints
     * $user->initials agrees on who is who.
     */
    public function getInitialsAttribute(): string
    {
        if ($this->id !== null && in_array($this->role, ['admin', 'teacher'], true)) {
            $map = self::staffInitials();

            if (isset($map[$this->id]) && (self::$initialsNames[$this->id] ?? null) === $this->name) {
                return $map[$this->id];
            }

            $map = self::staffInitials(fresh: true);

            if (isset($map[$this->id])) {
                return $map[$this->id];
            }
        }

        return self::initialsOptions((string) $this->name)[0];
    }

    /** A new face, a new name or a departure can change somebody else's letters. */
    protected static function booted(): void
    {
        $forget = fn () => self::$initialsMap = null;

        static::saved($forget);
        static::deleted($forget);

        // allowed_roles stays in step with the account however it changes —
        // a Director login granted, admin access removed in Settings, a
        // Kitchen account made a teacher (App\Services\StaffRoles). Only once
        // the column is there (a fresh model, or code ahead of its migration,
        // has no such attribute and is read from the login type meanwhile).
        static::saving(function (self $user) {
            if (array_key_exists('allowed_roles', $user->getAttributes()) && $user->isDirty(['role', 'login_type', 'base_role'])) {
                $user->allowed_roles = \App\Services\StaffRoles::normalize($user);
            }
        });
    }

    /** @var array<int, string>|null */
    private static ?array $initialsMap = null;

    /** @var array<int, string> */
    private static array $initialsNames = [];

    /**
     * Everyone on the team's initials, no two alike.
     *
     * Earliest account first keeps its first choice; a later one with the
     * same letters takes its next option. Cached for the request, and redone
     * whenever somebody's name has changed since.
     *
     * @return array<int, string>
     */
    public static function staffInitials(bool $fresh = false): array
    {
        if (! $fresh && self::$initialsMap !== null) {
            return self::$initialsMap;
        }

        $taken = [];
        $map = [];
        $names = static::whereIn('role', ['admin', 'teacher'])->orderBy('id')->pluck('name', 'id');

        foreach ($names as $id => $name) {
            $options = self::initialsOptions((string) $name);
            $pick = collect($options)->first(fn (string $option) => ! isset($taken[$option])) ?? $options[0];
            $taken[$pick] = true;
            $map[$id] = $pick;
        }

        self::$initialsNames = $names->all();

        return self::$initialsMap = $map;
    }

    /**
     * The letters a name could go by, best first.
     *
     * Two words: first and last initial, then the same numbered ("BJ2") for
     * a second person with them. One word: the first letter with the next
     * capital ("LaQuora" → LQ) or else the next letter ("Lana" → LA), then
     * each later letter in turn.
     *
     * @return list<string>
     */
    public static function initialsOptions(string $name): array
    {
        $words = preg_split('/\s+/', trim(preg_replace('/[^\pL\s]/u', '', $name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return ['?'];
        }

        $first = Str::upper(Str::substr($words[0], 0, 1));
        $rest = count($words) > 1 ? end($words) : Str::substr($words[0], 1);
        $options = [];

        if (count($words) > 1) {
            // A second Beth Jones is "BJ2", not "BO" — letters from inside the
            // surname read as somebody else's initials (QA retest, 16 Nov 2026).
            $initials = $first.Str::upper(Str::substr($rest, 0, 1));

            return [$initials, ...array_map(fn (int $n) => $initials.$n, range(2, 9))];
        }

        if (preg_match('/\p{Lu}/u', $rest, $capital)) {
            $options[] = $first.$capital[0];
        }

        foreach (mb_str_split($rest) as $letter) {
            $options[] = $first.Str::upper($letter);
        }

        $options = array_values(array_unique($options));

        return $options === [] ? [$first] : $options;
    }

    /* ---- the time clock at the door ----

       Credentials that open the clock and nothing else. Not the password: the
       screen is in a lobby with a queue behind it, and a password typed there
       stops being one. Same shape as the guardians' door PINs — an HMAC index
       to find the row by, a hash to prove it with — so the table on its own is
       neither a list of cards nor a list of PINs. */

    /**
     * What somebody does, as distinct from what they may open.
     *
     * `role` is the account — admin or teacher — and it decides which screens
     * they see. This is the job, and it decides nothing: it is what a rota, a
     * timesheet and a staff list read to tell one teacher from another.
     *
     * Validated against this list so the filters on the staff screens have
     * something finite to offer, rather than a column of one-off spellings.
     */
    public const JOB_ROLES = [
        'Director',
        'Lead Teacher',
        'Assistant',
        'Floater',
        'Substitute',
        // Was "Cook" (Jordan, 23 Dec 2026): the Role now decides access, and
        // Kitchen is the job. A stored "Cook" reads as Kitchen (jobRoleOrLegacy).
        'Kitchen',
        'Administrator',
    ];

    /**
     * The job, falling back to the account role for anybody without one.
     *
     * Every existing staff member is in that position, so the fallback is the
     * difference between a staff list that reads sensibly the moment this
     * ships and one that is a column of dashes until somebody edits sixteen
     * records.
     */
    public function jobRole(): string
    {
        // A Kitchen or Chores login with no job reads as its login type, not
        // "Teacher" — it is a teacher account, but nobody calls it that.
        return $this->jobRoleOrLegacy()
            ?? ($this->isLimitedLogin() ? $this->loginTypeLabel() : ucfirst((string) $this->role));
    }

    /**
     * The job as stored, or the one an old row implies: a teacher whose
     * employment type was the retired "Lead" (StaffRule::LEGACY_EMPLOYMENT)
     * is a Lead Teacher. What the job pickers preselect, so the next save
     * stores it properly.
     */
    public function jobRoleOrLegacy(): ?string
    {
        if (filled($this->job_role)) {
            return $this->job_role === 'Cook' ? 'Kitchen' : $this->job_role;
        }

        return $this->employment === 'LEAD' && $this->role === 'teacher' ? 'Lead Teacher' : null;
    }

    /**
     * Narrow to people whose job reads as this.
     *
     * Has to match jobRole() rather than the column alone. Everybody hired
     * before the field existed has it empty and reads as their account role,
     * so a filter that only looked at the column would offer "Teacher" and
     * then return nobody at all — which is exactly what it did.
     */
    /**
     * The part of the centre they belong to, where the centre runs departments.
     *
     * Nullable and staying that way: a centre with no departments should not be
     * made to invent one to hire somebody, and every report that groups by
     * department prints the unassigned as exactly that.
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function scopeJobRoleIs($query, string $role)
    {
        $unset = fn ($q) => $q->whereNull('job_role')->orWhere('job_role', '');
        // Untitled teachers on the retired "Lead" employment type read as Lead
        // Teacher (jobRoleOrLegacy), not as Teacher.
        $legacyLead = fn ($q) => $q->where('employment', 'LEAD')->where('role', 'teacher');
        // Untitled Kitchen and Chores logins read as Kitchen and Chores (jobRole).
        $ordinary = fn ($q) => $q->whereNull('login_type')->orWhereNotIn('login_type', self::LIMITED_LOGIN_TYPES);
        $loginType = strtolower($role);

        // A stored "Cook" is Kitchen now (JOB_ROLES, 23 Dec 2026).
        $stored = $role === 'Kitchen' ? ['Kitchen', 'Cook'] : [$role];

        return $query->where(fn ($outer) => $outer
            ->whereIn('job_role', $stored)
            ->orWhere(fn ($fallback) => $fallback
                ->where($unset)
                ->where('role', strtolower($role))
                ->where($ordinary)
                ->where(fn ($q) => $q->whereNull('employment')->orWhere('employment', '!=', 'LEAD')->orWhere('role', '!=', 'teacher')))
            ->when(in_array($loginType, self::LIMITED_LOGIN_TYPES, true), fn ($q) => $q->orWhere(fn ($limited) => $limited
                ->where($unset)
                ->where('role', 'teacher')
                ->where('login_type', $loginType)
                ->where(fn ($e) => $e->whereNull('employment')->orWhere('employment', '!=', 'LEAD'))))
            ->when($role === 'Lead Teacher', fn ($q) => $q->orWhere(fn ($lead) => $lead->where($unset)->where($legacyLead))));
    }

    /**
     * The jobs a given set of people actually read as, for a filter to offer.
     *
     * Built from the people rather than from JOB_ROLES, so the list never
     * offers a job nobody holds and filters to an empty page.
     *
     * @param  \Illuminate\Support\Collection<int, self>  $people
     */
    public static function jobRolesAmong($people)
    {
        return $people->map(fn (self $person) => $person->jobRole())->unique()->sort()->values();
    }
    /** How many wrong PINs before the clock stops answering to that number. */
    public const KIOSK_MAX_ATTEMPTS = 5;

    public const KIOSK_LOCKOUT_MINUTES = 5;

    /**
     * The staff number as it is printed and read aloud — S-1001.
     *
     * Derived from the row rather than stored, so it cannot drift from it and
     * there is no second thing to allocate when somebody is hired.
     */
    public function staffId(): string
    {
        return 'S-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    /**
     * The name, told apart from anyone else on the team with the same one
     * (QA B-08: two Beth Jones) — "Beth Jones · PreK", or "Beth Jones ·
     * S-0057" when the room does not tell them apart either. Just the name
     * for everybody else.
     */
    public function distinctName(): string
    {
        $twins = self::sameNameStaff()[self::nameKey($this->name)] ?? [];
        if (count($twins) < 2) {
            return (string) $this->name;
        }

        $sameRoom = collect($twins)->filter(fn ($room) => $room === $this->classroom)->count() > 1;

        return $this->name.' · '.(filled($this->classroom) && ! $sameRoom ? $this->classroom : $this->staffId());
    }

    /** Staff names held by more than one account: name key => [id => room]. Once per request. */
    public static function sameNameStaff(): array
    {
        return once(fn () => self::query()->whereIn('role', ['teacher', 'admin'])->get(['id', 'name', 'classroom'])
            ->groupBy(fn (self $u) => self::nameKey($u->name))
            ->filter(fn ($group) => $group->count() > 1)
            ->map(fn ($group) => $group->pluck('classroom', 'id')->all())
            ->all());
    }

    private static function nameKey(?string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $name)));
    }

    /**
     * What a secret is looked up by.
     *
     * Keyed on the app key, so a stolen table is not a list of four-digit
     * numbers to try offline. Unique for PINs since QA K2 (16 Nov 2026): two
     * people choosing 1234 is refused at the form and by the database's
     * unique index on kiosk_pin_index, rather than resolved at the screen.
     */
    public static function kioskIndexFor(string $secret): string
    {
        return hash_hmac('sha256', $secret, config('app.key'));
    }

    /**
     * Whether somebody else already answers to these four digits.
     *
     * A single indexed lookup, which is the other thing the HMAC index buys:
     * the hash cannot be searched, but the index can, so asking "is this PIN
     * taken" costs one row rather than a bcrypt check against every member of
     * staff.
     *
     * It does tell whoever is setting it that *somebody* holds that number.
     * With four digits and a handful of staff that is a small thing to give
     * away, and much smaller than the alternative: two people on one PIN means
     * the clock cannot tell them apart, so it has to stop and ask — every
     * morning, to both of them, for as long as the collision stands. Since
     * QA K2 (16 Nov 2026) it cannot stand: the column is unique, and this is
     * what turns that into a sentence on the form rather than a database error.
     */
    public static function kioskPinTaken(string $pin, ?self $except = null): bool
    {
        // Any staff member's or any parent's (QA K2, 16 Nov 2026).
        return \App\Rules\UniqueKioskPin::taken($pin, $except);
    }
    /**
     * Issue a card, and hand its code back once.
     *
     * The code is what the QR encodes. It is returned rather than stored,
     * because a card whose number can be read back out of the database is one
     * anybody with database access can clone. Reprinting means regenerating,
     * which also — correctly — retires the old card.
     */
    public function issueCard(): string
    {
        $code = Str::random(40);

        $this->forceFill([
            'card_index' => static::kioskIndexFor($code),
            'card_hash' => Hash::make($code),
            'card_issued_at' => now(),
        ])->save();

        return $code;
    }

    public function hasCard(): bool
    {
        return filled($this->card_hash);
    }

    /**
     * Set the digits somebody keys in when the card is in a coat pocket.
     *
     * Callers validate first — config('kiosk.pin_length') digits and
     * not kioskPinTaken() — see StaffCardController::pin, the one screen
     * that sets it. The unique index on kiosk_pin_index is the backstop.
     */
    public function setKioskPin(string $pin): void
    {
        $this->forceFill([
            'kiosk_pin_index' => static::kioskIndexFor($pin),
            'kiosk_pin_hash' => Hash::make($pin),
            // How long it is, never what it is: kiosk:duplicate-pins lists
            // the PINs that no longer fit config('kiosk.pin_length').
            'kiosk_pin_length' => strlen($pin),
            'kiosk_failed_attempts' => 0,
            'kiosk_locked_until' => null,
        ])->save();
    }

    public function hasKioskPin(): bool
    {
        return filled($this->kiosk_pin_hash);
    }

    /**
     * A PIN on file that the keypads no longer take (23 Dec 2026: staff PINs
     * went from six digits to four). The office sets a new one.
     */
    public function kioskPinNeedsReset(): bool
    {
        $length = $this->kiosk_pin_length !== null ? (int) $this->kiosk_pin_length : \App\Console\Commands\KioskDuplicatePins::OLD_STAFF_LENGTH;

        return $this->hasKioskPin() && $length !== (int) config('kiosk.staff_pin_length');
    }

    /** "Set", "Not set", or the old PIN that needs replacing — for the Staff pages. */
    public function kioskPinState(): string
    {
        return match (true) {
            ! $this->hasKioskPin() => 'none',
            $this->kioskPinNeedsReset() => 'old',
            default => 'set',
        };
    }

    public function kioskIsLocked(): bool
    {
        return $this->kiosk_locked_until !== null && $this->kiosk_locked_until->isFuture();
    }

    /** Count a wrong try, and stop answering after too many. */
    public function noteKioskFailure(): void
    {
        $attempts = (int) $this->kiosk_failed_attempts + 1;

        $this->forceFill([
            'kiosk_failed_attempts' => $attempts,
            'kiosk_locked_until' => $attempts >= self::KIOSK_MAX_ATTEMPTS
                ? now()->addMinutes(self::KIOSK_LOCKOUT_MINUTES)
                : $this->kiosk_locked_until,
        ])->save();
    }

    public function clearKioskFailures(): void
    {
        if ($this->kiosk_failed_attempts === 0 && $this->kiosk_locked_until === null) {
            return;
        }

        $this->forceFill(['kiosk_failed_attempts' => 0, 'kiosk_locked_until' => null])->save();
    }
}
