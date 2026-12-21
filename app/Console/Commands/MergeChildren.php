<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PlansLoggedChanges;
use App\Models\Child;
use App\Services\AuditTrail;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One child entered as several records, folded into one (QA round 7, B-07:
 * five Jace Millers, LAN 10102–10106).
 *
 *   php artisan children:merge 10102 10103 10104 10105 10106            plan only, writes nothing
 *   php artisan children:merge 10102 10103 10104 10105 10106 --apply    writes it, logged
 *   php artisan children:merge --undo=<batch>                           puts it back
 *
 * Every row that points at a folded record — attendance, door sign-ins,
 * DSS marks, booked days, documents, notes, contacts, messages, invites —
 * moves to the kept record, except one that would give the kept record two
 * of the same thing (the same day's attendance, the same contact twice).
 * Those stay where they are and are listed. A folded record's own status
 * history stays on it. The folded records are then archived, not deleted,
 * so nothing is lost. The kept record's own fields are never changed: its
 * date of birth, hours and room stay as they are, and differences are listed
 * for staff to decide.
 */
class MergeChildren extends Command
{
    use PlansLoggedChanges;

    protected $signature = 'children:merge
        {keep? : LAN of the record to keep}
        {others?* : LANs of the records to fold into it}
        {--apply : Write the merge (without it, only the plan is printed)}
        {--undo= : Undo the merge with this batch id}';

    protected $description = 'Fold duplicate child records into one — plan first, archived not deleted, logged and undoable';

    /** History that belongs to the record it was written on. */
    private const STAYS = ['child_status_changes'];

    private const ITEM = 'merge';

    /** @var array<string, array<string, true>> table|index => unique values already on, or moving to, the kept record */
    private array $taken = [];

    public function handle(): int
    {
        $this->changes = $this->taken = [];

        if ($this->option('undo')) {
            $batch = (string) $this->option('undo');
            $result = $this->undoBatch($batch);
            // The office's activity log hears about the undo too (QA FA-05).
            if ($result === self::SUCCESS && preg_match('/^merge-(.+)-\d{8}-\d{6}$/', $batch, $m) && ($kept = Child::where('lan', $m[1])->first())) {
                AuditTrail::record('child_unmerged', 'Undid the merge into LAN '.$kept->lan.' (batch '.$batch.').', $kept, trim($kept->first_name.' '.$kept->last_name), ['batch' => $batch]);
            }

            return $result;
        }

        $keep = Child::where('lan', (string) $this->argument('keep'))->first();
        $lans = collect((array) $this->argument('others'))->map(fn ($l) => (string) $l)->unique()->values();
        $others = Child::whereIn('lan', $lans)->orderBy('lan')->get();

        if (! $keep || $lans->isEmpty() || $others->count() !== $lans->count() || $lans->contains($keep->lan)) {
            $this->error('Give the LAN to keep, then one or more other LANs, all on file and all different.');

            return self::FAILURE;
        }

        $name = fn (Child $c) => preg_replace('/\s+/', '', mb_strtolower($c->first_name.$c->last_name));
        if ($others->contains(fn (Child $c) => $name($c) !== $name($keep))) {
            $this->error('Only records with the same name are merged. Different: '.$others->reject(fn (Child $c) => $name($c) === $name($keep))->map(fn ($c) => "LAN {$c->lan} {$c->first_name} {$c->last_name}")->implode(', '));

            return self::FAILURE;
        }

        $this->line(($this->option('apply') ? '' : 'PLAN ONLY — ').'Merge into LAN '.$keep->lan.' '.$keep->first_name.' '.$keep->last_name.' · database '.DB::connection()->getDatabaseName());
        $this->newLine();

        $tables = collect(Schema::getTables())->pluck('name')
            ->filter(fn ($t) => ! in_array($t, self::STAYS, true) && Schema::hasColumn($t, 'child_id'))->sort()->values();

        foreach ($tables as $table) {
            $this->claimKept($table, $keep->id);
        }

        // One app grown-up per child (QA FA-01): once the kept record has one,
        // any other moves across as a contact without the app, listed below.
        $hasAppParent = DB::table('child_people')->where('child_id', $keep->id)->where('is_app_parent', true)->exists();

        $differences = [];
        foreach ($others as $other) {
            $label = "LAN {$other->lan}";
            $moved = $stayed = [];
            $staysBehind = [];

            foreach ($tables as $table) {
                foreach (DB::table($table)->where('child_id', $other->id)->orderBy('id')->get() as $row) {
                    $clash = $this->clashes($table, $row);
                    // A comment goes where its attendance goes.
                    if (! $clash && $table === 'attendance_comments' && in_array((int) $row->attendance_id, $staysBehind['attendances'] ?? [], true)) {
                        $clash = true;
                    }

                    if ($clash) {
                        $stayed[$table] = ($stayed[$table] ?? 0) + 1;
                        $staysBehind[$table][] = (int) $row->id;

                        continue;
                    }

                    $this->change(self::ITEM, $table, (int) $row->id, "{$label} {$table}", 'child_id', $row->child_id, $keep->id);
                    if ($table === 'child_people' && ! empty($row->is_app_parent)) {
                        if ($hasAppParent) {
                            $this->change(self::ITEM, $table, (int) $row->id, "{$label} {$table}", 'is_app_parent', $row->is_app_parent, 0, 'The kept record already has its app grown-up.');
                            $who = DB::table('people')->where('id', $row->person_id)->value('name');
                            $differences[] = ($who ?: 'A contact')." was the app grown-up on LAN {$other->lan}; LAN {$keep->lan} keeps its own, so they move across without the app.";
                        }
                        $hasAppParent = true;
                    }
                    $moved[$table] = ($moved[$table] ?? 0) + 1;
                }
            }

            // Archived, as the Archive button leaves it: history kept, off the roll.
            if (! $other->isArchived()) {
                $note = 'Merged into LAN '.$keep->lan.' (children:merge).';
                $this->change(self::ITEM, 'children', $other->id, $label, 'status_before_archive', $other->status_before_archive, $other->status, $note);
                $this->change(self::ITEM, 'children', $other->id, $label, 'status', $other->status, Child::ARCHIVED);
                $this->change(self::ITEM, 'children', $other->id, $label, 'archived_at', $other->archived_at, Carbon::now()->toDateTimeString());
            }

            $this->line("LAN {$other->lan} → LAN {$keep->lan}");
            $this->line('  moves: '.($moved ? collect($moved)->map(fn ($n, $t) => "{$n} {$t}")->implode(', ') : 'nothing'));
            $this->line('  stays on LAN '.$other->lan.' (the kept record already has the same day or contact): '.($stayed ? collect($stayed)->map(fn ($n, $t) => "{$n} {$t}")->implode(', ') : 'nothing'));
            $this->line('  then archived');

            foreach (['birth_date' => 'date of birth', 'classroom' => 'room', 'drop_off_time' => 'drop-off', 'pick_up_time' => 'pick-up', 'dss_case_no' => 'DSS case', 'dss_cin' => 'DSS CIN'] as $field => $what) {
                // A date read back with a midnight time is still the same date.
                $plain = fn ($v) => $v === null ? null : preg_replace('/^(\d{4}-\d{2}-\d{2}) 00:00:00$/', '$1', (string) $v);
                $theirs = $plain($this->norm($other->getRawOriginal($field)));
                $ours = $plain($this->norm($keep->getRawOriginal($field)));
                if ($theirs !== null && $theirs !== $ours) {
                    $differences[] = "LAN {$other->lan} has {$what} ".$theirs.'; LAN '.$keep->lan.' has '.($ours ?? 'none').'.';
                }
            }
        }

        if ($differences !== []) {
            $this->newLine();
            $this->line('FOR STAFF — the kept record is not changed; check these by hand:');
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

        $result = $this->writeChanges('merge-'.$keep->lan, 'children:merge');

        // In the activity log the office reads, not only the undo table (QA FA-05).
        if ($result === self::SUCCESS) {
            $batch = (string) DB::table('data_cleanup_log')->where('batch', 'like', 'merge-'.$keep->lan.'-%')->latest('id')->value('batch');
            AuditTrail::record(
                'child_merged',
                'Merged '.$others->map(fn (Child $c) => 'LAN '.$c->lan)->implode(', ').' into LAN '.$keep->lan.'; the duplicate'.($others->count() > 1 ? 's were' : ' was').' archived. Undo: children:merge --undo='.$batch,
                $keep,
                trim($keep->first_name.' '.$keep->last_name),
                ['kept' => $keep->id, 'folded' => $others->pluck('id')->all(), 'batch' => $batch],
            );
        }

        return $result;
    }

    /** The table's unique indexes that include child_id, as their other columns. */
    private function uniqueKeys(string $table): array
    {
        static $cache = [];

        return $cache[$table] ??= collect(Schema::getIndexes($table))
            ->filter(fn ($i) => $i['unique'] && ! $i['primary'] && in_array('child_id', $i['columns'], true))
            ->map(fn ($i) => array_values(array_diff($i['columns'], ['child_id'])))
            ->values()->all();
    }

    private function key(string $table, array $columns, object $row): string
    {
        return $table.'|'.implode(',', $columns).'|'.implode('|', array_map(fn ($c) => (string) $this->norm($row->{$c}), $columns));
    }

    private function claimKept(string $table, int $keepId): void
    {
        $keys = $this->uniqueKeys($table);
        if ($keys === []) {
            return;
        }
        foreach (DB::table($table)->where('child_id', $keepId)->get() as $row) {
            foreach ($keys as $columns) {
                $this->taken[$this->key($table, $columns, $row)] = true;
            }
        }
    }

    /** Whether moving the row would give the kept record two of the same; if not, it is claimed. */
    private function clashes(string $table, object $row): bool
    {
        $keys = array_map(fn ($columns) => $this->key($table, $columns, $row), $this->uniqueKeys($table));

        foreach ($keys as $key) {
            if (isset($this->taken[$key])) {
                return true;
            }
        }
        foreach ($keys as $key) {
            $this->taken[$key] = true;
        }

        return false;
    }
}
