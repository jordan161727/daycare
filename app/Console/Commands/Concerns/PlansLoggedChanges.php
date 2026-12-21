<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A data fix as a plan first, then written in one transaction and logged
 * field by field in data_cleanup_log so --undo can put it back — the way
 * data:cleanup-2026-11 works, shared by children:merge and data:cleanup-qa
 * (QA round 7).
 *
 * A field change logs old and new. A deleted row logs the whole row as JSON
 * under the field ROW, so undo can insert it again. Writing refuses a field
 * somebody has changed since the plan was made; undo skips one changed since
 * the fix.
 */
trait PlansLoggedChanges
{
    /** The log's field name for a whole row deleted. */
    protected const ROW = '*row*';

    /** @var list<array{item: string, table: string, id: int, label: string, field: string, old: mixed, new: mixed, note: ?string}> */
    protected array $changes = [];

    protected function change(string $item, string $table, int $id, string $label, string $field, mixed $old, mixed $new, ?string $note = null): void
    {
        if ($this->norm($old) === $this->norm($new)) {
            return;
        }

        $this->changes[] = compact('item', 'table', 'id', 'label', 'field', 'old', 'new', 'note');
    }

    protected function deleteRow(string $item, string $table, object $row, string $label, ?string $note = null): void
    {
        $this->changes[] = ['item' => $item, 'table' => $table, 'id' => (int) $row->id, 'label' => $label, 'field' => self::ROW, 'old' => json_encode((array) $row), 'new' => null, 'note' => $note];
    }

    protected function printChanges(): void
    {
        $this->line('CHANGES ('.count($this->changes).')');
        foreach (collect($this->changes)->groupBy('item') as $item => $rows) {
            $this->line("== {$item} (".count($rows).')');
            foreach ($rows as $c) {
                $this->line($c['field'] === self::ROW
                    ? sprintf('  %s [%s #%d]: DELETE%s', $c['label'], $c['table'], $c['id'], $c['note'] ? '   — '.$c['note'] : '')
                    : sprintf('  %s [%s #%d] %s: %s → %s%s', $c['label'], $c['table'], $c['id'], $c['field'], $this->shown($c['old'], $c['field']), $this->shown($c['new'], $c['field']), $c['note'] ? '   — '.$c['note'] : ''));
            }
        }
    }

    protected function writeChanges(string $prefix, string $command): int
    {
        if (! Schema::hasTable('data_cleanup_log')) {
            $this->error('Run `php artisan migrate` first: data_cleanup_log is needed.');

            return self::FAILURE;
        }
        if ($this->changes === []) {
            $this->info('Nothing to change.');

            return self::SUCCESS;
        }

        $batch = $prefix.'-'.Carbon::now()->format('Ymd-His');
        $by = get_current_user() ?: 'shell';

        DB::transaction(function () use ($batch, $by) {
            foreach ($this->changes as $c) {
                if ($c['field'] === self::ROW) {
                    $current = DB::table($c['table'])->where('id', $c['id'])->first();
                    if ($current === null || $this->norm(json_encode((array) $current)) !== $this->norm($c['old'])) {
                        throw new \RuntimeException("{$c['label']} changed since the plan was made — nothing written. Run again.");
                    }
                    DB::table($c['table'])->where('id', $c['id'])->delete();
                } else {
                    $current = DB::table($c['table'])->where('id', $c['id'])->value($c['field']);
                    if ($this->norm($current) !== $this->norm($c['old'])) {
                        throw new \RuntimeException("{$c['label']} {$c['field']} changed since the plan was made — nothing written. Run again.");
                    }
                    DB::table($c['table'])->where('id', $c['id'])->update([$c['field'] => $c['new']]);
                }

                DB::table('data_cleanup_log')->insert([
                    'batch' => $batch, 'item' => Str::limit($c['item'], 60, ''), 'table_name' => $c['table'], 'record_id' => $c['id'], 'field' => $c['field'],
                    'old_value' => $c['old'], 'new_value' => $c['new'], 'note' => $c['note'] ? Str::limit($c['note'], 495) : null,
                    'run_by' => $by, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->newLine();
        $this->info(count($this->changes)." change(s) written. Batch: {$batch}");
        $this->line("Undo with: php artisan {$command} --undo={$batch}");

        return self::SUCCESS;
    }

    protected function undoBatch(string $batch): int
    {
        $rows = Schema::hasTable('data_cleanup_log')
            ? DB::table('data_cleanup_log')->where('batch', $batch)->whereNull('undone_at')->orderByDesc('id')->get()
            : collect();
        if ($rows->isEmpty()) {
            $this->error("Nothing to undo for batch {$batch}.");

            return self::FAILURE;
        }

        $skipped = 0;
        DB::transaction(function () use ($rows, &$skipped) {
            foreach ($rows as $r) {
                if ($r->field === self::ROW) {
                    if (DB::table($r->table_name)->where('id', $r->record_id)->exists()) {
                        $this->warn("Skipped {$r->table_name} #{$r->record_id}: a row with that id exists again.");
                        $skipped++;

                        continue;
                    }
                    DB::table($r->table_name)->insert(json_decode($r->old_value, true));
                } else {
                    $current = DB::table($r->table_name)->where('id', $r->record_id)->value($r->field);
                    if ($this->norm($current) !== $this->norm($r->new_value)) {
                        $this->warn("Skipped {$r->table_name} #{$r->record_id} {$r->field}: changed since the fix.");
                        $skipped++;

                        continue;
                    }
                    DB::table($r->table_name)->where('id', $r->record_id)->update([$r->field => $r->old_value]);
                }
                DB::table('data_cleanup_log')->where('id', $r->id)->update(['undone_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->info(($rows->count() - $skipped).' change(s) undone'.($skipped ? ", {$skipped} skipped" : '').'.');

        return $skipped ? self::FAILURE : self::SUCCESS;
    }

    private function shown(mixed $value, string $field): string
    {
        if ($value === null) {
            return 'null';
        }
        // Secrets are logged for undo, never printed.
        if (preg_match('/password|token|hash|_index$/', $field)) {
            return '(hidden)';
        }

        return '"'.Str::limit((string) $value, 60).'"';
    }

    /** Values as stored, compared loosely enough for numbers and dates read back as strings. */
    protected function norm(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        $v = (string) $v;
        $json = json_decode($v, true);

        if (is_array($json)) {
            ksort($json);

            return json_encode(array_map(fn ($x) => $x === null ? null : (string) $x, $json));
        }

        return $v;
    }
}
