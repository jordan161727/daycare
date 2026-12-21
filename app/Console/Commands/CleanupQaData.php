<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PlansLoggedChanges;
use App\Models\Child;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The test and QA data left on the live system by testing (QA round 7, B-11).
 *
 *   php artisan data:cleanup-qa                                  plan only, writes nothing
 *   php artisan data:cleanup-qa --apply                          writes every group but drafts
 *   php artisan data:cleanup-qa --only=messages --apply          one group
 *   php artisan data:cleanup-qa --drafts=2026-12-14 --apply      also deletes that unpublished week
 *   php artisan data:cleanup-qa --undo=<batch>                   puts a run back
 *
 * Records are found by what marks them as test data — "(test)" staff at
 * @angelnest.test, the name "QA …", a staff message whose whole text is
 * "test" — never by row id, so the plan reads the same on a copy. Nothing
 * with history is deleted:
 *
 *   staff     the "(test)" accounts: Inactive, sign-in and kiosk access
 *             removed (a new random password, the issued card and the PIN
 *             cleared). Sign-in history stays.
 *   punches   those accounts' time-clock punches (Teacher Tess's 14–15 Dec):
 *             deleted.
 *   visits    test sign-ins on real children — Ava Cruz, Liam Diaz, Noah
 *             Bennett — signed out within 5 minutes of signing in, and the
 *             edit history of those days: deleted. Their longer or still-open
 *             visits are listed, not touched.
 *   child     QA Testchild: archived.
 *   people    "QA Contact One/Two", "QA Pickup": deleted, only while
 *             nothing at all points at them.
 *   messages  staff messages whose whole text is "test", "test
 *             announcement" or "zfdfdxcz": archived. Only the message —
 *             a family's thread it sits in is left alone.
 *   chores    "QA …" chores: switched off. Their check-offs stay.
 *   drafts    an unpublished staff schedule week, only when named with
 *             --drafts: its shifts and the week are deleted.
 *   photos    the "(test)" accounts' profile photos: cleared, the file
 *             deleted (B-11, Dec 2026).
 *   imports   enrollment-form uploads left behind by an import that was
 *             never saved or skipped (qa-enrollment-form.png and the like):
 *             older than a day, so no session can reach them any more. The
 *             file names are random, so they are found by age, not name —
 *             the plan lists each with its date and size first.
 *
 * Every change is logged in data_cleanup_log (a deleted row in full), so
 * --undo restores it.
 */
class CleanupQaData extends Command
{
    use PlansLoggedChanges;

    protected $signature = 'data:cleanup-qa
        {--apply : Write the changes (without it, only the plan is printed)}
        {--only=* : Only these groups: staff, punches, visits, child, people, messages, chores, drafts, photos, imports}
        {--drafts=* : Unpublished staff schedule weeks to delete, by Monday (YYYY-MM-DD)}
        {--undo= : Undo the run with this batch id}';

    protected $description = 'Clean up test/QA data (QA round 7) — plan first, archived where history exists, logged and undoable';

    public const GROUPS = ['staff', 'punches', 'visits', 'child', 'people', 'messages', 'chores', 'drafts', 'photos', 'imports'];

    /** Where an enrollment-form import keeps its pages until it is saved or skipped. */
    public const IMPORTS_DIR = 'child-imports';

    /** Files to delete once the database changes are written (they cannot be logged for undo). */
    private array $files = [];

    /** The real children QA signed in and out to test the kiosk. */
    public const TESTED_CHILDREN = [['Ava', 'Cruz'], ['Liam', 'Diaz'], ['Noah', 'Bennett']];

    /** A visit this short (sign-in to sign-out) on those children was a test tap. */
    public const TEST_VISIT_MINUTES = 5;

    public const TEST_MESSAGES = ['test', 'test announcement', 'zfdfdxcz'];

    public const QA_PEOPLE = ['QA Contact One', 'QA Contact Two', 'QA Pickup'];

    /** @var list<string> */
    private array $notes = [];

    public function handle(): int
    {
        $this->changes = $this->notes = $this->files = [];

        if ($this->option('undo')) {
            return $this->undoBatch((string) $this->option('undo'));
        }

        $only = collect((array) $this->option('only'))->flatMap(fn ($v) => explode(',', (string) $v))->map(fn ($v) => trim($v))->filter()->values();
        if ($only->diff(self::GROUPS)->isNotEmpty()) {
            $this->error('Unknown group: '.$only->diff(self::GROUPS)->implode(', ').'. Choose from: '.implode(', ', self::GROUPS));

            return self::FAILURE;
        }
        $wants = fn (string $group) => $only->isEmpty() || $only->contains($group);

        $this->line(($this->option('apply') ? '' : 'PLAN ONLY — ').'QA data cleanup · database '.DB::connection()->getDatabaseName());
        $this->newLine();

        if ($wants('staff')) {
            $this->staff();
        }
        if ($wants('punches')) {
            $this->punches();
        }
        if ($wants('visits')) {
            $this->visits();
        }
        if ($wants('child')) {
            $this->child();
        }
        if ($wants('people')) {
            $this->people();
        }
        if ($wants('messages')) {
            $this->messages();
        }
        if ($wants('chores')) {
            $this->chores();
        }
        if ($wants('drafts')) {
            $failed = $this->drafts();
            if ($failed !== null) {
                $this->error($failed);

                return self::FAILURE;
            }
        }

        if ($wants('photos')) {
            $this->photos();
        }
        if ($wants('imports')) {
            $this->imports();
        }

        $this->printChanges();

        if ($this->files !== []) {
            $this->newLine();
            $this->line('FILES TO DELETE ('.count($this->files).') — not undoable');
            foreach ($this->files as [$path, $why, $disk]) {
                $this->line('  '.$path.'   — '.$why);
            }
        }

        if ($this->notes !== []) {
            $this->newLine();
            $this->line('NOT CHANGED — for you to decide');
            foreach ($this->notes as $note) {
                $this->line('  - '.$note);
            }
        }

        if (! $this->option('apply')) {
            $this->newLine();
            $this->line('PLAN ONLY — nothing was changed. Add --apply to write it.');

            return self::SUCCESS;
        }

        $result = $this->writeChanges('cleanup-qa', 'data:cleanup-qa');

        // Files last, and only once the database part is written.
        if ($result === self::SUCCESS) {
            foreach ($this->files as [$path, , $disk]) {
                \Illuminate\Support\Facades\Storage::disk($disk)->delete($path);
            }
            if ($this->files !== []) {
                $this->info(count($this->files).' file(s) deleted.');
            }
        }

        return $result;
    }

    private function photos(): void
    {
        foreach (DB::table('users')->whereIn('id', $this->testStaffIds())->whereNotNull('avatar_path')->orderBy('id')->get() as $u) {
            $this->change('photos', 'users', $u->id, "user {$u->id} {$u->name}", 'avatar_path', $u->avatar_path, null, 'Test photo: cleared; the file is deleted.');
            // Profile photos are on the public disk (ProfileController).
            if (\Illuminate\Support\Facades\Storage::disk('public')->exists($u->avatar_path)) {
                $this->files[] = [$u->avatar_path, "{$u->name}'s test photo", 'public'];
            }
        }
    }

    private function imports(): void
    {
        $storage = \Illuminate\Support\Facades\Storage::disk();
        $cutoff = Carbon::now()->subDay()->getTimestamp();
        foreach ($storage->files(self::IMPORTS_DIR) as $path) {
            $at = $storage->lastModified($path);
            if ($at < $cutoff) {
                $this->files[] = [$path, 'import draft never saved or skipped, uploaded '.date('Y-m-d H:i', $at).', '.round($storage->size($path) / 1024).' KB', null];
            }
        }
    }

    private function staff(): void
    {
        $item = 'staff';
        $users = DB::table('users')->where('name', 'like', '%(test)')->where('email', 'like', '%@angelnest.test')->orderBy('id')->get();

        foreach ($users as $u) {
            $label = "user {$u->id} {$u->name}";
            $this->change($item, 'users', $u->id, $label, 'employment', $u->employment, 'INACTIVE', 'Test account: off the schedule, kiosk refuses it. Sign-in history kept.');
            // Nobody knows the new password, so the account cannot be signed into.
            $this->change($item, 'users', $u->id, $label, 'password', $u->password, Hash::make(Str::random(40)));
            $this->change($item, 'users', $u->id, $label, 'remember_token', $u->remember_token, null);
            foreach (['card_index', 'card_hash', 'card_issued_at', 'kiosk_pin_index', 'kiosk_pin_hash', 'kiosk_pin_length'] as $field) {
                if (Schema::hasColumn('users', $field)) {
                    $this->change($item, 'users', $u->id, $label, $field, $u->{$field}, null);
                }
            }
        }
    }

    /** The "(test)" staff accounts, as the staff group finds them. */
    private function testStaffIds(): array
    {
        return DB::table('users')->where('name', 'like', '%(test)')->where('email', 'like', '%@angelnest.test')->pluck('id')->all();
    }

    private function punches(): void
    {
        $ids = $this->testStaffIds();
        // Corrections first, so the punch each one corrects is never deleted from under it.
        $punches = DB::table('time_punches')->whereIn('user_id', $ids)->orderByRaw('corrects_id is null')->orderByDesc('id')->get();
        $names = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');

        foreach ($punches as $p) {
            $this->deleteRow('punches', 'time_punches', $p, "punch {$p->id} {$names[$p->user_id]} {$p->type} {$p->punched_at}", $p->voided_at ? 'already voided' : null);
        }
    }

    private function visits(): void
    {
        foreach (self::TESTED_CHILDREN as [$first, $last]) {
            $child = Child::query()->whereRaw('LOWER(TRIM(first_name)) = ?', [mb_strtolower($first)])->whereRaw('LOWER(TRIM(last_name)) = ?', [mb_strtolower($last)])->first();
            if (! $child) {
                continue;
            }

            foreach (DB::table('attendances')->where('child_id', $child->id)->whereNotNull('signed_in_at')->orderBy('attendance_date')->get() as $a) {
                $minutes = $a->signed_out_at ? (strtotime($a->signed_out_at) - strtotime($a->signed_in_at)) / 60 : null;
                $label = "LAN {$child->lan} {$first} {$last} {$a->attendance_date}";

                if ($minutes !== null && $minutes >= 0 && $minutes < self::TEST_VISIT_MINUTES) {
                    $this->deleteRow('visits', 'attendances', $a, $label.' '.substr((string) $a->signed_in_at, 11, 5).'–'.substr((string) $a->signed_out_at, 11, 5), 'Signed out '.round($minutes, 1).' min after signing in.');
                    foreach (DB::table('attendance_amendments')->where('child_id', $child->id)->whereDate('attendance_date', $a->attendance_date)->where('session', $a->session)->get() as $am) {
                        $this->deleteRow('visits', 'attendance_amendments', $am, "{$label} edit history ({$am->action})");
                    }
                } elseif ($a->attendance_date >= '2026-11-01' && ($minutes === null || $minutes < 180)) {
                    $this->notes[] = $label.': '.($minutes === null ? 'signed in at '.substr((string) $a->signed_in_at, 11, 5).' and never signed out' : 'a '.round($minutes).'-minute visit').' — looks like testing; left alone.';
                }
            }
        }
    }

    private function child(): void
    {
        foreach (Child::query()->whereRaw("LOWER(TRIM(first_name)) = 'qa'")->whereRaw("LOWER(TRIM(last_name)) = 'testchild'")->orderBy('lan')->get() as $c) {
            if ($c->isArchived()) {
                continue;
            }
            $label = "LAN {$c->lan} {$c->first_name} {$c->last_name}";
            $this->change('child', 'children', $c->id, $label, 'status_before_archive', $c->status_before_archive, $c->status, 'Test record: archived, history kept.');
            $this->change('child', 'children', $c->id, $label, 'status', $c->status, Child::ARCHIVED);
            $this->change('child', 'children', $c->id, $label, 'archived_at', $c->getRawOriginal('archived_at'), Carbon::now()->toDateTimeString());
        }
    }

    private function people(): void
    {
        // Every column that points at a person, read from the schema so a new one is not missed.
        $refs = collect(Schema::getTables())->pluck('name')->flatMap(fn ($t) => collect(Schema::getForeignKeys($t))
            ->filter(fn ($f) => $f['foreign_table'] === 'people')->map(fn ($f) => [$t, $f['columns'][0]]))->values();

        foreach (DB::table('people')->whereIn('name', self::QA_PEOPLE)->orderBy('id')->get() as $p) {
            $used = $refs->map(fn ($r) => [$r[0], DB::table($r[0])->where($r[1], $p->id)->count()])->filter(fn ($r) => $r[1] > 0);
            if ($used->isNotEmpty()) {
                $this->notes[] = "person {$p->id} {$p->name} is still used (".$used->map(fn ($r) => "{$r[1]} {$r[0]}")->implode(', ').') — left alone.';

                continue;
            }
            $this->deleteRow('people', 'people', $p, "person {$p->id} {$p->name}", 'Test contact on no record.');
        }
    }

    private function messages(): void
    {
        $messages = DB::table('messages')->whereNull('archived_at')->whereNotNull('user_id')
            ->whereIn(DB::raw('LOWER(TRIM(body))'), self::TEST_MESSAGES)->orderBy('id')->get();

        foreach ($messages as $m) {
            $thread = DB::table('message_threads')->where('id', $m->thread_id)->first();
            $others = DB::table('messages')->where('thread_id', $m->thread_id)->where('id', '!=', $m->id)->whereNull('archived_at')->count();
            $where = $thread?->child_id
                ? "in child {$thread->child_id}'s family thread with {$others} other message(s) — the thread is left alone"
                : ($others > 0 ? "in a {$thread?->kind} thread with {$others} other message(s) — the thread is left alone" : 'alone in its '.($thread?->kind === 'ann' ? 'announcement' : 'thread'));
            $this->change('messages', 'messages', $m->id, "message {$m->id} \"{$m->body}\"", 'archived_at', null, Carbon::now()->toDateTimeString(), "Sent {$m->created_at}; {$where}.");
        }
    }

    private function chores(): void
    {
        foreach (DB::table('chores')->where('name', 'like', 'QA %')->orderBy('id')->get() as $c) {
            $this->change('chores', 'chores', $c->id, "chore {$c->id} {$c->name}", 'active', $c->active, 0, 'Switched off; its check-offs stay.');
        }
    }

    private function drafts(): ?string
    {
        $named = collect((array) $this->option('drafts'))->flatMap(fn ($v) => explode(',', (string) $v))->map(fn ($v) => trim($v))->filter()->unique();
        $unpublished = DB::table('staff_schedule_weeks')->whereNull('published_at')->orderBy('week_start')->get()
            ->keyBy(fn ($w) => substr((string) $w->week_start, 0, 10));

        foreach ($named as $monday) {
            if (! isset($unpublished[$monday])) {
                return "No unpublished staff schedule week starts on {$monday}. Unpublished weeks: ".($unpublished->keys()->implode(', ') ?: 'none').'.';
            }
        }

        foreach ($unpublished as $monday => $week) {
            $shifts = DB::table('staff_shifts')->whereDate('week_start', $monday)->orderBy('id')->get();
            if (! $named->contains($monday)) {
                $this->notes[] = "Unpublished staff schedule week of {$monday} ({$shifts->count()} shifts) — kept. Delete with --drafts={$monday}.";

                continue;
            }
            foreach ($shifts as $shift) {
                $this->deleteRow('drafts', 'staff_shifts', $shift, "shift {$shift->id} ({$shift->shift_date}, user {$shift->user_id})");
            }
            $this->deleteRow('drafts', 'staff_schedule_weeks', $week, "week of {$monday}", "Unpublished draft, {$shifts->count()} shifts.");
        }

        return null;
    }
}
