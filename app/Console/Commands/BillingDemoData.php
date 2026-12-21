<?php

namespace App\Console\Commands;

use App\Models\BillingAccount;
use App\Models\BillingEntry;
use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Attendance;
use App\Models\AttendanceComment;
use App\Models\ChildNote;
use App\Models\Person;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A sample family for looking at the billing account sheet and its picker.
 *
 * Not for production. It adds the Rivera family from the profile draft —
 * Mateo (PreK, DSS + $25 parent share, a severe peanut allergy) and his sister
 * Lucia (School Age, $185 private pay) — with their mother Ana paying, their
 * father Luis barred from collecting, one shared billing account, and a month
 * of Monday charges and payments that leaves $10 owed. Mateo's record is
 * filled in as the draft shows it: the documents checklist (two papers still
 * missing), this month's attendance with one absence, his enrollment history
 * and note, and a teacher comment, an office note and a health note.
 *
 * Notes are credited to the first director (and the comment to a PreK
 * teacher when there is one) rather than to made-up staff accounts, which
 * would show up on Staff and payroll.
 *
 * Everything it writes hangs off the two children, which carry MARKER in
 * "How to recognise them", so --undo removes exactly that and nothing else.
 */
class BillingDemoData extends Command
{
    protected $signature = 'demo:family
        {--undo : Remove the sample family this wrote, and nothing else}
        {--force : Skip the "running as production" question — for a local box whose .env says production}';

    /** Its first name, from when it only filled in the billing account. */
    protected $aliases = ['demo:billing'];

    protected $description = 'Add (or remove) a sample family: shared billing account, documents, a month of attendance, history and notes';

    public const MARKER = 'Sample family (demo:billing)';

    public function handle(): int
    {
        if (app()->isProduction() && ! $this->option('undo') && ! $this->option('force')) {
            if (! $this->confirm('This app is running as production. Add the sample family anyway?', false)) {
                $this->warn('Nothing written.');

                return self::SUCCESS;
            }
        }

        return $this->option('undo') ? $this->undo() : $this->write();
    }

    private function write(): int
    {
        if (Child::where('description', self::MARKER)->exists()) {
            $this->warn('The sample family is already there. Run with --undo first to start again.');

            return self::SUCCESS;
        }

        [$mateo, $account] = DB::transaction(function () {
            // LANs after the highest in use, so no real child is touched.
            $lan = (int) Child::query()->pluck('lan')->map(fn ($l) => (int) $l)->max() + 1;

            $mateo = Child::create([
                'lan' => (string) $lan, 'first_name' => 'Mateo', 'last_name' => 'Rivera', 'nickname' => 'Teo',
                'status' => 'Active', 'classroom' => 'PreK', 'birth_date' => '2023-04-11', 'enrolled_on' => '2026-09-08',
                'description' => self::MARKER, 'pay_type' => 'dss_share', 'parent_share' => 25, 'weekly_tuition' => 265,
                'dss_case_no' => 'S4410287D', 'dss_cin' => 'KD31175Q',
                'alerts' => [['type' => 'allergy', 'text' => 'Peanuts', 'severity' => 'severe']],
            ]);
            $lucia = Child::create([
                'lan' => (string) ($lan + 1), 'first_name' => 'Lucia', 'last_name' => 'Rivera',
                'status' => 'Active', 'classroom' => 'School Age', 'birth_date' => '2019-02-03', 'enrolled_on' => '2025-09-02',
                'description' => self::MARKER, 'pay_type' => 'private', 'weekly_tuition' => 185,
            ]);

            $ana = Person::create(['name' => 'Ana Rivera', 'cell' => '+17165550148', 'email' => 'ana.rivera@example.com']);
            $luis = Person::create(['name' => 'Luis Rivera', 'cell' => '+17165550162']);
            foreach ([$mateo, $lucia] as $child) {
                ChildPerson::create(['child_id' => $child->id, 'person_id' => $ana->id, 'relationship' => 'Mother', 'is_guardian' => true, 'can_pickup' => true, 'is_emergency' => true, 'pays_fees' => true, 'gets_texts' => true, 'priority' => 1]);
                ChildPerson::create(['child_id' => $child->id, 'person_id' => $luis->id, 'relationship' => 'Father', 'restriction' => 'Court order — must not collect']);
            }

            $account = BillingAccount::open('Rivera family');
            Child::whereKey([$mateo->id, $lucia->id])->update(['billing_account_id' => $account->id]);

            // Four Mondays of $210 against $830 paid — one week was $10 short:
            // the sheet's "$10 owed".
            $monday = Carbon::today()->startOfWeek(Carbon::MONDAY);
            $payments = [[210, 'Clover card', 'card ending 4417'], [200, 'Clover cash', null], [210, 'Clover card', 'card ending 4417'], [210, 'Clover card', 'card ending 4417']];
            foreach ([3, 2, 1, 0] as $i => $weeksAgo) {
                $week = $monday->copy()->subWeeks($weeksAgo);
                $account->postWeeklyCharge($week);
                [$amount, $method, $note] = $payments[$i];
                $paidOn = $weeksAgo === 0 ? Carbon::today()->max($week) : $week->copy()->addDays(4);
                $account->entries()->create(['kind' => BillingEntry::PAYMENT, 'amount' => $amount, 'posted_on' => $paidOn->toDateString(), 'method' => $method, 'note' => $note]);
            }

            $this->fillRecord($mateo);

            return [$mateo->fresh(), $account];
        });

        $this->info('Sample family added: Mateo (LAN '.$mateo->lan.') and Lucia Rivera on billing account '.$account->number.', '.Child::money($account->balance()).' owed.');
        $this->line('  Open /children/'.$mateo->lan.' — Billing, Documents, Attendance, Enrollment history and Notes are filled in. Remove it with: php artisan demo:family --undo');

        return self::SUCCESS;
    }

    /** Mateo's record as the profile draft shows it. */
    private function fillRecord(Child $mateo): void
    {
        $director = User::where('role', 'admin')->orderBy('id')->first();
        $teacher = User::where('role', 'teacher')->orderByRaw("classroom = 'PreK' desc")->orderBy('id')->first() ?? $director;
        $tz = config('app.timezone');
        // Times are kept in the app timezone, as the register writes them.
        $at = fn (string $when) => Carbon::parse($when, $tz);

        $mateo->update([
            'schedule_days' => [1, 2, 3, 4, 5], 'drop_off_time' => '07:30', 'pick_up_time' => '16:30',
            'enrollment_note' => 'Subsidy authorization ends Mar 31, 2027. Renewal packet due Mar 1.',
            'enrollment_note_at' => $at('2026-10-26 14:45'),
        ]);

        // The checklist: five on file, the medical statement and immunizations still to come.
        foreach ([
            ['enrollment_packet', '2026-08-31', null], ['policy_agreement', '2026-08-31', null],
            ['allergy_care_plan', '2026-09-02', '2027-09-02'], ['handbook', '2026-08-31', null], ['child_profile', '2026-10-26', null],
        ] as [$kind, $signed, $expires]) {
            $mateo->documents()->create(['kind' => $kind, 'name' => Child::DOCUMENT_KINDS[$kind], 'signed_on' => $signed, 'expires_on' => $expires, 'uploaded_by' => $director?->id]);
        }

        // History in the draft's words, replacing the "Added" line made just now.
        $mateo->statusChanges()->delete();
        foreach ([
            ['2026-08-31 10:05', 'status', null, 'Pending', null],
            ['2026-09-08 08:00', 'status', 'Pending', 'Active', 'first day'],
            ['2026-10-26 14:40', 'note', 'Photo consent signed (amendment)', 'Active', null],
        ] as [$when, $event, $from, $to, $note]) {
            $change = $mateo->statusChanges()->create(['event' => $event, 'from_status' => $from, 'to_status' => $to, 'note' => $note, 'changed_by' => $event === 'note' ? $director?->id : null]);
            $change->forceFill(['created_at' => $at($when), 'updated_at' => $at($when)])->saveQuietly();
        }

        // This month so far: in every weekday before today but one, a little after 7:30.
        $day = Carbon::today($tz)->startOfMonth();
        $absent = null;
        $lastIn = null;
        while ($day->lt(Carbon::today($tz))) {
            if (! $day->isWeekend()) {
                if ($absent === null && $day->day >= 3) {
                    $absent = $day->copy(); // one day off sick
                } else {
                    $in = $day->copy()->setTime(7, 25 + ($day->day * 7) % 16);
                    $lastIn = Attendance::create([
                        'child_id' => $mateo->id, 'attendance_date' => $day->toDateString(), 'session' => 'FULL',
                        'signed_in_at' => $in->copy(), 'signed_out_at' => $day->copy()->setTime(16, 30 + $day->day % 9),
                    ]);
                }
            }
            $day->addDay();
        }

        // A teacher's comment at check-in, an office note and a health note.
        if ($lastIn && $teacher) {
            $comment = AttendanceComment::create([
                'attendance_id' => $lastIn->id, 'child_id' => $mateo->id, 'date' => $lastIn->attendance_date,
                'user_id' => $teacher->id, 'author_role' => $teacher->role === 'teacher' ? 'teacher' : 'office', 'tag' => 'other', 'body' => 'Great day. Shared his cards at circle time.',
            ]);
            $comment->forceFill(['created_at' => Carbon::parse($lastIn->attendance_date, $tz)->setTime(16, 10)])->saveQuietly();
        }
        foreach ([['health', 'Mom says EpiPen expires Feb 2027. Ask for a new one in January.', '2026-11-03 09:15'], ['office', 'Photo amendment signed at pick-up.', '2026-10-26 14:40']] as [$kind, $body, $when]) {
            $note = ChildNote::create(['child_id' => $mateo->id, 'user_id' => $director?->id, 'kind' => $kind, 'body' => $body]);
            $note->forceFill(['created_at' => $at($when), 'updated_at' => $at($when)])->saveQuietly();
        }
    }

    private function undo(): int
    {
        $children = Child::where('description', self::MARKER)->get();
        if ($children->isEmpty()) {
            $this->info('No sample family to remove.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($children) {
            $accountIds = $children->pluck('billing_account_id')->filter()->unique();
            $personIds = ChildPerson::whereIn('child_id', $children->pluck('id'))->pluck('person_id')->unique();

            $children->each->delete();
            BillingAccount::whereKey($accountIds)->whereDoesntHave('children')->delete();
            // Only the people nobody else is linked to.
            Person::whereKey($personIds)->whereNotIn('id', ChildPerson::query()->select('person_id'))->delete();
        });

        $this->info('Sample family removed ('.$children->count().' children, their account and contacts).');

        return self::SUCCESS;
    }
}
