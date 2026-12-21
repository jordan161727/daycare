<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * The QA test data, before release (B-11, Dec 2026).
 *
 *   php artisan qa:cleanup                 lists everything and its counts; writes nothing
 *   php artisan qa:cleanup --force         does it
 *   php artisan qa:cleanup --undo=<batch>  puts the database part back
 *
 * The list, by group (data:cleanup-qa does the work, and documents each):
 *   staff     Teacher Tess, Chores Charlie, Kitchen Kim "(test)": switched off
 *             (Inactive, password, card and PIN gone); sign-in history kept
 *   punches   their time-clock punches: deleted
 *   photos    their profile photos: cleared, file deleted
 *   visits    test sign-ins of under 5 minutes on Ava Cruz, Liam Diaz, Noah
 *             Bennett, and that day's edit history: deleted
 *   child     QA Testchild (LAN 10117): archived
 *   people    QA Contact One / Two, QA Pickup: deleted while nothing points at them
 *   messages  "test", "test announcement", "zfdfdxcz": archived
 *   chores    "QA …" chores: switched off
 *   drafts    the unpublished staff schedule week of 14 Dec 2026: deleted
 *   imports   enrollment-form uploads never saved or skipped
 *             (qa-enrollment-form.png, qa-sparse-form.png): deleted
 *
 * Where a record has history — an account with sign-ins, a child with
 * attendance — it is switched off or archived rather than deleted, so no
 * report or audit entry loses what it points at. Everything in the database
 * is logged and undoable; deleted files are not.
 */
class QaCleanup extends Command
{
    /** The unpublished schedule draft QA made (Monday of 14–18 Dec 2026). */
    public const DRAFT_WEEK = '2026-12-14';

    protected $signature = 'qa:cleanup
        {--force : Do it (without it, only the list and counts are shown)}
        {--undo= : Undo a clean-up with this batch id}';

    protected $description = 'List, then remove, the QA test data before release (dry run unless --force)';

    public function handle(): int
    {
        if ($this->option('undo')) {
            return $this->call('data:cleanup-qa', ['--undo' => $this->option('undo')]);
        }

        $result = $this->call('data:cleanup-qa', array_filter([
            '--drafts' => [self::DRAFT_WEEK],
            '--apply' => (bool) $this->option('force'),
        ]));

        if (! $this->option('force') && $result === self::SUCCESS) {
            $this->newLine();
            $this->line('DRY RUN — nothing was changed. Run `php artisan qa:cleanup --force` to do it.');
        }

        return $result;
    }
}
