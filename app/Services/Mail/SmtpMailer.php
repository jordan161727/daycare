<?php

namespace App\Services\Mail;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends through Laravel's own mailer — the MAIL_* settings in .env, the same
 * SMTP account that carries the welcome, payslip and UPK emails (Jordan,
 * 10 Dec 2026: the centre's Gmail, info@littleangelsdc.com).
 *
 * Chosen with MAIL_SENDER=smtp; MailtrapMailer stays the default. Unlike
 * Mailtrap's sandbox, nothing here holds mail back: a staging copy pointed at
 * a real SMTP account mails real people.
 *
 * Logged like MailtrapMailer: category, masked address, outcome, time. Never
 * the body, never the SMTP password.
 */
class SmtpMailer implements Mailer
{
    public function sendEmail(
        string $to,
        ?string $toName,
        string $subject,
        string $html,
        string $text,
        string $category,
        array $inline = [],
        array $cc = [],
    ): void {
        try {
            Mail::send([], [], function (Message $message) use ($to, $toName, $subject, $html, $text, $inline, $cc) {
                $message->to($to, $toName ?: null)->subject($subject);
                if ($cc !== []) {
                    $message->cc(array_values($cc));
                }

                // The From address stays MAIL_FROM_ADDRESS (the account the
                // server lets us send as); only the name people see is ours.
                if (filled(config('mail.from.address'))) {
                    $message->from(config('mail.from.address'), config('services.mail_from_name') ?: config('mail.from.name'));
                }

                // Symfony swaps src="cid:<name>" in the HTML for the real
                // Content-ID of the part embedded under that name.
                foreach ($inline as $image) {
                    $message->getSymfonyMessage()->embedFromPath($image['path'], $image['cid'], $image['type']);
                }

                $message->getSymfonyMessage()->html($html)->text($text);
            });
        } catch (Throwable $e) {
            $this->log('warning', 'not sent', $category, $to);

            throw new MailSendError(null, $this->redact('The mail server did not take the email: '.$e->getMessage()));
        }

        $this->log('info', 'sent', $category, $to);
    }

    private function redact(string $message): string
    {
        $password = (string) config('mail.mailers.smtp.password');

        return $password === '' ? $message : str_replace($password, '[password]', $message);
    }

    private function log(string $level, string $what, string $category, string $to): void
    {
        Log::{$level}('[mail] '.$category.' '.$what, [
            'category' => $category,
            'to' => MailtrapMailer::mask($to),
            'via' => 'smtp',
            'at' => now()->toIso8601String(),
        ]);
    }
}
