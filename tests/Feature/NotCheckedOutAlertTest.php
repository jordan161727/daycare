<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Child;
use App\Services\Mail\Mailer;
use App\Services\Mail\MailSendError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class NotCheckedOutAlertTest extends TestCase
{
    use RefreshDatabase;

    private object $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 18:00:00'));

        $this->mailer = new class implements Mailer
        {
            public array $sent = [];

            public ?\Throwable $fail = null;

            public function sendEmail(string $to, ?string $toName, string $subject, string $html, string $text, string $category, array $inline = [], array $cc = []): void
            {
                if ($this->fail) {
                    throw $this->fail;
                }
                $this->sent[] = compact('to', 'subject', 'html', 'text', 'category', 'cc');
            }
        };
        $this->app->instance(Mailer::class, $this->mailer);
    }

    /** What the fake Mailtrap mailer was handed. */
    private function sent(): array
    {
        return $this->mailer->sent;
    }

    public function test_the_alert_is_copied_to_the_cc_addresses_but_not_on_a_test_send(): void
    {
        // 22 Dec 2026: to one address, copied to another, at 6 PM Eastern.
        config(['daycare.not_checked_out_alert.email' => 'office@example.test', 'daycare.not_checked_out_alert.cc' => 'owner@example.test, , second@example.test']);
        $this->attend($this->child('Maeve'), '08:42', null);

        $this->artisan('children:not-checked-out')->assertSuccessful();
        $this->assertSame('office@example.test', $this->sent()[0]['to']);
        $this->assertSame(['owner@example.test', 'second@example.test'], $this->sent()[0]['cc']);

        // --to is a test send: nobody else is copied.
        $this->artisan('children:not-checked-out', ['--to' => 'me@example.test'])->assertSuccessful();
        $this->assertSame([], $this->sent()[1]['cc']);

        // Scheduled at 18:00 in the center's timezone.
        $this->assertSame('America/New_York', config('app.timezone'));
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'children:not-checked-out'));
        $this->assertSame('0 18 * * *', $event->expression);
    }

    public function test_children_still_in_are_emailed_and_checked_out_ones_are_not(): void
    {
        config(['daycare.not_checked_out_alert.email' => 'office@example.test']);
        $this->attend($this->child('Maeve'), '08:42', null);
        $this->attend($this->child('Oscar'), '08:10', '16:30');

        $this->artisan('children:not-checked-out')->assertSuccessful();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('office@example.test', $sent[0]['to']);
        $this->assertStringStartsWith('1 child not checked out at 6:00 PM', $sent[0]['subject']);
        $this->assertStringContainsString('Maeve', $sent[0]['html']);
        $this->assertStringContainsString('8:42 AM', $sent[0]['html']);
        $this->assertStringNotContainsString('Oscar', $sent[0]['html']);
        // The "Brand header with count" design (15 Dec 2026).
        $html = $sent[0]['html'];
        $this->assertStringContainsString('Children not checked out', $html);
        $this->assertStringContainsString('as of 6:00 PM', $html);
        $this->assertMatchesRegularExpression('~data-email-count>1</div>~', $html);
        $this->assertSame(1, substr_count($html, 'data-email-child'));
        $this->assertStringContainsString('9h 18m', $html, 'time in since 8:42 AM');
        $this->assertStringContainsString('Still on site? No action needed.', $html);
        $this->assertStringContainsString('>Open attendance sheet</a>', $html);
        $this->assertStringContainsString(e(route('attendance.index', ['date' => '2026-12-10'])), $html);
        // Check out opens the register on that child.
        $this->assertMatchesRegularExpression('~href="[^"]*date=2026-12-10[^"]*search=Maeve[^"]*"[^>]*>Check out</a>~', $html);
        $this->assertStringContainsString(e(route('settings.company')), $html);
    }

    public function test_nothing_is_sent_when_everyone_is_out(): void
    {
        config(['daycare.not_checked_out_alert.email' => 'office@example.test']);
        $this->attend($this->child('Oscar'), '08:10', '16:30');

        $this->artisan('children:not-checked-out')->assertSuccessful();

        $this->assertSame([], $this->sent());
    }

    public function test_nothing_is_sent_without_an_address(): void
    {
        config(['daycare.not_checked_out_alert.email' => null]);
        $this->attend($this->child('Maeve'), '08:42', null);

        $this->artisan('children:not-checked-out')->assertSuccessful();

        $this->assertSame([], $this->sent());
    }

    public function test_yesterdays_open_check_in_is_not_counted(): void
    {
        config(['daycare.not_checked_out_alert.email' => 'office@example.test']);
        Attendance::create([
            'child_id' => $this->child('Maeve')->id,
            'attendance_date' => '2026-12-09',
            'session' => 'FULL',
            'signed_in_at' => Carbon::parse('2026-12-09 08:00:00'),
        ]);

        $this->artisan('children:not-checked-out')->assertSuccessful();

        $this->assertSame([], $this->sent());
    }

    public function test_a_mail_failure_is_reported_not_thrown(): void
    {
        config(['daycare.not_checked_out_alert.email' => 'office@example.test']);
        $this->attend($this->child('Maeve'), '08:42', null);
        $this->mailer->fail = new MailSendError(401, 'Unauthorized');

        $this->artisan('children:not-checked-out')
            ->expectsOutputToContain('still in): Unauthorized')
            ->assertFailed();
    }

    private function child(string $first): Child
    {
        return Child::create([
            'lan' => (string) (1000 + Child::count() + 1),
            'status' => 'Active',
            'first_name' => $first,
            'last_name' => 'Adkins',
            'classroom' => 'PreK',
            'birth_date' => '2022-12-15',
        ]);
    }

    private function attend(Child $child, string $in, ?string $out): void
    {
        Attendance::create([
            'child_id' => $child->id,
            'attendance_date' => '2026-12-10',
            'session' => 'FULL',
            'signed_in_at' => Carbon::parse('2026-12-10 '.$in.':00'),
            'signed_out_at' => $out ? Carbon::parse('2026-12-10 '.$out.':00') : null,
        ]);
    }
}
