<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Services\Mail\MailConfigError;
use App\Services\Mail\Mailer;
use App\Services\Mail\MailSendError;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Temporary (10 Dec 2026): an email listing the children still checked in
 * at closing. "Still in" is the register's own rule: a check-in on the day
 * and no check-out (MonthSheetController's `here`). Nobody still in, no email.
 *
 * Sent through Mailtrap (App\Services\Mail\Mailer), the same as the
 * temporary-password email. MAIL_MODE=sandbox lands it in the Mailtrap test
 * inbox; live delivers it.
 *
 * Off while NOT_CHECKED_OUT_ALERT_EMAIL is blank. To remove it for good,
 * delete this file, its test and the line in routes/console.php.
 */
class AlertNotCheckedOut extends Command
{
    protected $signature = 'children:not-checked-out
        {--to= : Send to this address instead of the configured one}
        {--date= : Check this day (Y-m-d) instead of today, for testing}';

    protected $description = 'Email the children checked in today who have not been checked out';

    public function handle(): int
    {
        $day = $this->option('date') ? Carbon::parse($this->option('date')) : today();
        $to = $this->option('to') ?: config('daycare.not_checked_out_alert.email');
        // Copied in (22 Dec 2026), comma-separated; not when --to sends a test elsewhere.
        $cc = $this->option('to') ? [] : array_values(array_filter(array_map('trim', explode(',', (string) config('daycare.not_checked_out_alert.cc')))));

        if (blank($to)) {
            $this->report('info', 'No NOT_CHECKED_OUT_ALERT_EMAIL set: nothing sent.', $day);

            return self::SUCCESS;
        }

        $rows = Attendance::with('child')
            ->whereDate('attendance_date', $day)
            ->whereNotNull('signed_in_at')
            ->whereNull('signed_out_at')
            ->orderBy('signed_in_at')
            ->get()
            ->filter(fn (Attendance $a) => $a->child !== null)
            ->unique('child_id')
            ->values();

        if ($rows->isEmpty()) {
            $this->report('info', 'Everyone is checked out: nothing sent.', $day);

            return self::SUCCESS;
        }

        $lines = $rows->map(fn (Attendance $a) => '• '.$a->child->displayName()
            .' ('.($a->child->classroom ?: 'no room').')'
            .' · checked in '.$a->signed_in_at->format('g:i A'))->all();

        $count = $rows->count();
        $subject = $count.' '.($count === 1 ? 'child' : 'children').' not checked out at '.now()->format('g:i A').' · '.$day->format('D, M j');
        $text = 'These children were checked in on '.$day->format('D, M j')." and have not been checked out:\n\n"
            .implode("\n", $lines)
            ."\n\nIf they have gone home, check them out on the attendance sheet.";

        try {
            app(Mailer::class)->sendEmail(
                to: $to,
                toName: null,
                subject: $subject,
                html: view('emails.checkout-reminder', [
                    'date' => $day,
                    'children' => $rows->map(fn (Attendance $a) => [
                        'name' => $a->child->displayName(),
                        'grade' => $a->child->classroom ?: 'No room',
                        'checked_in_at' => $a->signed_in_at,
                        // "Check out": the register on that day, opened on this child.
                        'url' => route('attendance.index', ['date' => $day->toDateString(), 'search' => $a->child->displayName()]),
                    ]),
                    'url' => route('attendance.index', ['date' => $day->toDateString()]),
                    'asOf' => now(),
                    'settingsUrl' => route('settings.company'),
                ])->render(),
                text: $text,
                category: 'Not checked out',
                cc: $cc,
            );
        } catch (MailConfigError|MailSendError $e) {
            $this->report('error', 'Not sent ('.$count.' still in): '.$e->getMessage(), $day);

            return self::FAILURE;
        }

        $via = config('services.mail_sender') === 'smtp' ? 'smtp' : 'mailtrap '.(config('services.mailtrap.mode') ?: 'sandbox');
        $this->report('info', 'Sent to '.$to.($cc ? ', cc '.implode(', ', $cc) : '').' ('.$via.'): '.$subject, $day);

        return self::SUCCESS;
    }

    /**
     * To the console and to laravel.log, so a scheduled 6 PM run leaves a
     * line whatever happened — sent, nothing to send, or failed.
     */
    private function report(string $level, string $message, Carbon $day): void
    {
        $level === 'error' ? $this->error($message) : $this->info($message);

        Log::{$level}('[children:not-checked-out] '.$message, ['day' => $day->toDateString()]);
    }
}
