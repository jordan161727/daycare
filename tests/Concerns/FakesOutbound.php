<?php

namespace Tests\Concerns;

use App\Services\Mail\Mailer;
use App\Services\ParentPush;
use App\Services\Texter;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * Nothing leaves the test (QA automation, Dec 2026): texts, app pushes and
 * every kind of email are caught in memory, where a test can read them.
 *
 *   $this->fakeOutbound();
 *   ... act ...
 *   $this->texts;   // [['from' => ..., 'to' => ..., 'body' => ..., 'secret' => bool], ...]
 *   $this->pushes;  // [['people' => [personId, ...], 'title' => ..., 'body' => ..., 'data' => [...]], ...]
 *   $this->emails;  // [['to' => ..., 'subject' => ..., 'category' => ...], ...] (the account Mailer)
 *
 * Mail::fake() and Notification::fake() are on as well, for anything sent
 * through Laravel's own mail or notifications.
 */
trait FakesOutbound
{
    /** @var array<int, array{from: string, to: string, body: string, secret: bool}> */
    public array $texts = [];

    /** @var array<int, array{people: array<int, int>, title: string, body: string, data: array}> */
    public array $pushes = [];

    /** @var array<int, array{to: string, subject: string, category: string}> */
    public array $emails = [];

    protected function fakeOutbound(bool $fakeNotifications = true): void
    {
        Mail::fake();
        // A test of database notices (the bell) keeps the real notifier: they
        // only ever write a row, and the texts, pushes and mail stay faked.
        if ($fakeNotifications) {
            Notification::fake();
        }

        $test = $this;

        $this->app->instance(Texter::class, new class($test) extends Texter
        {
            public function __construct(private object $test) {}

            public function send(string $from, string $to, string $body, array $mediaUrls = []): bool
            {
                $this->test->texts[] = ['from' => $from, 'to' => $to, 'body' => $body, 'secret' => false];

                return true;
            }

            public function sendSecret(string $from, string $to, string $body, string $logBody): bool
            {
                $this->test->texts[] = ['from' => $from, 'to' => $to, 'body' => $body, 'secret' => true];

                return true;
            }
        });

        $this->app->instance(ParentPush::class, new class($test) extends ParentPush
        {
            public function __construct(private object $test) {}

            public function send(array $personIds, string $title, string $body, array $data = []): int
            {
                $this->test->pushes[] = ['people' => array_values($personIds), 'title' => $title, 'body' => $body, 'data' => $data];

                return count($personIds);
            }
        });

        $this->app->instance(Mailer::class, new class($test) implements Mailer
        {
            public function __construct(private object $test) {}

            public function sendEmail(string $to, ?string $toName, string $subject, string $html, string $text, string $category, array $inline = [], array $cc = []): void
            {
                $this->test->emails[] = ['to' => $to, 'subject' => $subject, 'category' => $category];
            }
        });
    }

    /** Texts sent to one number, compared by digits only. */
    protected function textsTo(string $phone): array
    {
        $digits = fn (string $p) => substr(preg_replace('/\D/', '', $p), -10);

        return array_values(array_filter($this->texts, fn ($t) => $digits($t['to']) === $digits($phone)));
    }
}
