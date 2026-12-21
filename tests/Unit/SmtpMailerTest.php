<?php

namespace Tests\Unit;

use App\Services\Mail\Mailer;
use App\Services\Mail\MailSendError;
use App\Services\Mail\MailtrapMailer;
use App\Services\Mail\SmtpMailer;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * The SMTP mailer, over Laravel's array transport (phpunit.xml), and the
 * MAIL_SENDER switch that picks it.
 */
class SmtpMailerTest extends TestCase
{
    public function test_mail_sender_picks_the_mailer(): void
    {
        config(['services.mail_sender' => 'smtp']);
        $this->assertInstanceOf(SmtpMailer::class, app(Mailer::class));

        config(['services.mail_sender' => 'mailtrap', 'services.mailtrap' => ['token' => 't', 'inbox_id' => '1', 'mode' => 'sandbox', 'from' => 'a@b.test']]);
        $this->assertInstanceOf(MailtrapMailer::class, app(Mailer::class));
    }

    public function test_it_sends_html_text_and_the_inline_logo_from_the_configured_address(): void
    {
        config(['mail.from.address' => 'info@centre.test', 'mail.from.name' => 'Little Angels']);

        (new SmtpMailer)->sendEmail(
            'ana@example.test', 'Ana', 'Your password', '<p><img src="cid:angelnest-logo"> Hi</p>', 'Hi', 'temporary-password',
            [['cid' => 'angelnest-logo', 'path' => resource_path('mail/logo.png'), 'type' => 'image/png']],
        );

        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);

        $email = $sent[0]->getOriginalMessage();
        $this->assertSame('ana@example.test', $email->getTo()[0]->getAddress());
        $this->assertSame('Ana', $email->getTo()[0]->getName());
        $this->assertSame('info@centre.test', $email->getFrom()[0]->getAddress());
        $this->assertSame('Your password', $email->getSubject());
        $this->assertSame('Hi', $email->getTextBody());
        $this->assertCount(1, $email->getAttachments());
        // The cid: reference must point at the embedded part's real Content-ID.
        $this->assertStringContainsString('cid:', $sent[0]->toString());
        $this->assertStringContainsString('Content-Disposition: inline', $sent[0]->toString());
    }

    public function test_a_transport_failure_is_a_mail_send_error_without_the_password(): void
    {
        config(['mail.mailers.smtp.password' => 'app-pass-1234']);
        Mail::shouldReceive('send')->andThrow(new RuntimeException('535 bad login for app-pass-1234'));

        try {
            (new SmtpMailer)->sendEmail('ana@example.test', null, 'S', '<p>x</p>', 'x', 'test');
            $this->fail('Expected MailSendError');
        } catch (MailSendError $e) {
            $this->assertStringContainsString('535 bad login', $e->getMessage());
            $this->assertStringNotContainsString('app-pass-1234', $e->getMessage());
        }
    }
}
