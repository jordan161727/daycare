<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PlansLoggedChanges;
use App\Models\User;
use App\Services\AuditTrail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * One person entered as two staff records, folded into one (QA B-08, Dec 2026)
 * — the staff twin of children:merge.
 *
 *   php artisan staff:merge S-0057 S-0041            plan only, writes nothing
 *   php artisan staff:merge S-0057 S-0041 --apply    writes it, logged
 *   php artisan staff:merge --undo=<batch>           puts it back
 *
 * Everything that points at a folded account — punches, shifts, timesheets,
 * room check-ins, time off, leave, payslips, notes and messages they wrote,
 * whatever they recorded or approved — moves to the kept account. Except:
 *
 *  - a DAY the kept account already has (a punch, shift, timesheet line or
 *    room check-in on the same date, time off from the same date, a payslip
 *    for the same period): that stays where it is and is listed, because
 *    moving it would count the day twice — two people's hours as one;
 *  - the record of the account itself: its sign-ins (login history), its
 *    role log and the activity log's "who did it", which stay true to the
 *    account that was used.
 *
 * The folded account is then switched off, not deleted: Inactive, a new
 * random password, its card and PIN cleared. The kept record's own fields
 * are never changed; differences (room, job, email) are listed for the
 * office to decide. An admin account is never folded: admin access is its
 * own decision (Staff › Works as).
 */
class MergeStaff extends Command
{
    use PlansLoggedChanges;

    protected $signature = 'staff:merge
        {keep? : Staff ID to keep (S-0057, or 57)}
        {others?* : Staff IDs to fold into it}
        {--apply : Write the merge (without it, only the plan is printed)}
        {--undo= : Undo the merge with this batch id}';

    protected $description = 'Fold duplicate staff records into one — plan first, switched off not deleted, logged and undoable';

    /** History that belongs to the account it happened on. */
    private const STAYS = ['activity_log.actor_id', 'login_events.user_id', 'login_events.by_user_id', 'role_logs.staff_id', 'sessions.user_id'];

    /** The person's own day-by-day rows: one per day, so a day the kept account has stays put. */
    private const DAYS = [
        'time_punches.user_id' => 'work_date',
        'staff_shifts.user_id' => 'shift_date',
        'timesheet_entries.user_id' => 'work_date',
        'staff_room_checkins.user_id' => 'started_at',
        'staff_time_off.user_id' => 'date',
        'payroll_slips.user_id' => 'period_start',
    ];

    private const ITEM = 'merge';

    public function handle(): int
    {
        $this->changes = [];

        if ($this->option('undo')) {
            return $this->undoBatch((string) $this->option('undo'));
        }

        $id = fn ($v) => (int) preg_replace('/\D/', '', (string) $v);
        $keep = User::find($id($this->argument('keep')));
        $ids = collect((array) $this->argument('others'))->map($id)->filter()->unique()->values();
        $others = User::whereIn('id', $ids)->orderBy('id')->get();

        if (! $keep || $ids->isEmpty() || $others->count() !== $ids->count() || $ids->contains($keep->id)) {
            $this->error('Give the staff ID to keep, then one or more other staff IDs, all on file and all different.');

            return self::FAILURE;
        }

        $name = fn (User $u) => preg_replace('/\s+/', '', mb_strtolower($u->name));
        if ($others->contains(fn (User $u) => $name($u) !== $name($keep))) {
            $this->error('Only records with the same name are merged. Different: '.$others->reject(fn (User $u) => $name($u) === $name($keep))->map(fn (User $u) => $u->staffId().' '.$u->name)->implode(', '));

            return self::FAILURE;
        }
        if ($admin = $others->first(fn (User $u) => $u->isAdminAccount())) {
            $this->error($admin->staffId().' is an admin account. Remove its admin access first (Staff › Works as) — that is its own decision.');

            return self::FAILURE;
        }

        $this->line(($this->option('apply') ? '' : 'PLAN ONLY — ').'Merge into '.$keep->staffId().' '.$keep->name.' · database '.DB::connection()->getDatabaseName());

        $columns = $this->userColumns();
        $differences = [];

        foreach ($others as $other) {
            $label = $other->staffId().' '.$other->name;
            $moved = $stayed = [];

            foreach ($columns as $column) {
                [$table, $field] = explode('.', $column);
                $day = self::DAYS[$column] ?? null;
                $keptDays = $day ? $this->daysOf($table, $field, $day, $keep->id) : [];

                foreach (DB::table($table)->where($field, $other->id)->orderBy('id')->get() as $row) {
                    if ($day !== null && isset($keptDays[substr((string) $row->{$day}, 0, 10)])) {
                        $stayed[$table] = ($stayed[$table] ?? 0) + 1;

                        continue;
                    }
                    $this->change(self::ITEM, $table, (int) $row->id, "{$label} {$table}", $field, $row->{$field}, $keep->id);
                    $moved[$column] = ($moved[$column] ?? 0) + 1;
                }
            }

            // Switched off, not deleted: nobody can sign in or clock in as it.
            $users = DB::table('users')->where('id', $other->id)->first();
            $off = 'Merged into '.$keep->staffId().': switched off, history kept.';
            $this->change(self::ITEM, 'users', $other->id, $label, 'employment', $users->employment, 'INACTIVE', $off);
            $this->change(self::ITEM, 'users', $other->id, $label, 'password', $users->password, Hash::make(Str::random(40)));
            foreach (['card_index', 'card_hash', 'kiosk_pin_index', 'kiosk_pin_hash'] as $f) {
                if (property_exists($users, $f)) {
                    $this->change(self::ITEM, 'users', $other->id, $label, $f, $users->{$f}, null);
                }
            }

            $this->line("{$label} → {$keep->staffId()}");
            $this->line('  moves: '.($moved ? collect($moved)->map(fn ($n, $c) => "{$n} {$c}")->implode(', ') : 'nothing'));
            $this->line('  stays on '.$other->staffId().' (the kept record already has that day): '.($stayed ? collect($stayed)->map(fn ($n, $t) => "{$n} {$t}")->implode(', ') : 'nothing'));
            $this->line('  then switched off (Inactive, no password, card or PIN)');

            foreach (['classroom' => 'home room', 'job_role' => 'job', 'email' => 'email', 'phone' => 'phone', 'start_date' => 'start date', 'pay_rate' => 'pay rate'] as $field => $what) {
                $a = (string) ($keep->getRawOriginal($field) ?? '');
                $b = (string) ($other->getRawOriginal($field) ?? '');
                if ($b !== '' && $a !== $b) {
                    $differences[] = "{$what}: {$keep->staffId()} has \"".($a === '' ? '—' : $a)."\", {$other->staffId()} has \"{$b}\"";
                }
            }
        }

        if ($differences !== []) {
            $this->line('FOR THE OFFICE — the kept record is not changed; check these by hand:');
            foreach (array_unique($differences) as $line) {
                $this->line('  - '.$line);
            }
        }

        $this->newLine();
        $this->printChanges();

        if (! $this->option('apply')) {
            $this->newLine();
            $this->line('PLAN ONLY — nothing was changed. Add --apply to write it.');

            return self::SUCCESS;
        }

        $result = $this->writeChanges('staff-merge-'.$keep->id, 'staff:merge');
        if ($result === self::SUCCESS && $this->changes !== []) {
            AuditTrail::record('staff_merged', 'Merged '.$others->map(fn (User $u) => $u->staffId())->implode(', ').' into '.$keep->staffId().' '.$keep->name.'; the duplicate'.($others->count() > 1 ? 's were' : ' was').' switched off.', $keep, $keep->name, ['merged' => $others->pluck('id')->all()]);
        }

        return $result;
    }

    /** table.column for every column with a foreign key to users, but history that stays. */
    private function userColumns(): array
    {
        $columns = [];
        foreach (Schema::getTables() as $t) {
            $table = $t['name'];
            if (! Schema::hasColumn($table, 'id')) {
                continue; // a link table (message_reads): nothing to log a row by
            }
            foreach (Schema::getForeignKeys($table) as $fk) {
                if ($fk['foreign_table'] === 'users' && count($fk['columns']) === 1) {
                    $columns[] = $table.'.'.$fk['columns'][0];
                }
            }
        }

        return array_values(array_diff(array_unique($columns), self::STAYS));
    }

    /** @return array<string, true> the dates the kept account already has in this table */
    private function daysOf(string $table, string $field, string $day, int $keepId): array
    {
        return DB::table($table)->where($field, $keepId)->pluck($day)
            ->mapWithKeys(fn ($v) => [substr((string) $v, 0, 10) => true])->all();
    }
}
