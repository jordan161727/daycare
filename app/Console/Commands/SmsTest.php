<?php

namespace App\Console\Commands;

use App\Services\Texter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Send one test text through Twilio and wait for its outcome (9 Dec 2026).
 *
 * Twilio's delivery report can't reach a laptop, so on a local box the log
 * would only ever say "accepted". This asks Twilio itself, every few
 * seconds, until the text is delivered or has failed, and writes that to
 * storage/logs/twilio-YYYY-MM-DD.log like the live delivery report would.
 *
 *   php artisan sms:test +15855550134
 *   php artisan sms:test +15855550134 --body="Hello from AngelNest"
 */
class SmsTest extends Command
{
    protected $signature = 'sms:test
        {to : The phone to text, e.g. +15855550134}
        {--body= : The words (default: a short test line)}
        {--from= : The line to send from (default: the Office line)}
        {--wait=40 : Seconds to wait for Twilio\'s verdict}';

    protected $description = 'Send one test text through Twilio and log whether it was delivered';

    /** What Twilio's common refusals mean, in plain words. */
    private const HINTS = [
        21211 => 'The number to text is not a valid phone number.',
        21408 => 'Texting that country is switched off: Twilio Console > Messaging > Settings > Geo permissions.',
        21610 => 'That phone replied STOP to this number. It has to text START first.',
        21612 => 'This Twilio number cannot reach that phone (often another country, or a landline). Test with a US/Canada mobile, or ask Twilio support about sending there.',
        21614 => 'That number is not a mobile phone, so it cannot get texts.',
        30003 => 'The phone is switched off or out of reach.',
        30004 => 'The phone has blocked this number.',
        30005 => 'The number does not exist or is no longer in service.',
        30006 => 'The number is a landline or cannot get texts.',
        30007 => 'The carrier filtered the text as spam.',
        30034 => 'A2P 10DLC registration is not approved yet: Twilio Console > Messaging > Regulatory Compliance.',
    ];

    public function handle(): int
    {
        if (config('daycare.messages.driver') !== 'twilio') {
            $this->error('DAYCARE_SMS_DRIVER is not "twilio" in .env, so nothing would be sent. Set it, then run php artisan config:clear.');

            return self::FAILURE;
        }

        $to = Texter::e164($this->argument('to'));
        $from = Texter::e164($this->option('from') ?: config('daycare.messages.office_line'));
        $body = $this->option('body') ?: 'AngelNest test from '.config('daycare.company.name').'. No reply needed.';

        if (! $to) {
            $this->error('That is not a phone number.');

            return self::FAILURE;
        }

        $this->line("Texting {$to} from {$from}…");
        $before = now();
        if (! app(Texter::class)->send($from, $to, $body)) {
            $this->error('Twilio refused it straight away. The reason is in storage/logs/twilio-'.now()->format('Y-m-d').'.log.');

            return self::FAILURE;
        }

        $sid = $this->lastSid($before);
        if (! $sid) {
            $this->warn('Twilio took it, but its id was not found in the log, so its outcome cannot be checked.');

            return self::SUCCESS;
        }
        $this->line("Twilio took it: {$sid}. Waiting for the outcome…");

        $deadline = now()->addSeconds((int) $this->option('wait'));
        $state = null;
        do {
            sleep(3);
            $state = $this->lookUp($sid);
        } while ($state && in_array($state['status'], ['accepted', 'queued', 'sending', 'scheduled'], true) && now()->lt($deadline));

        if (! $state) {
            $this->warn('Could not ask Twilio about it. Look it up in Twilio Console > Monitor > Logs > Messaging: '.$sid);

            return self::SUCCESS;
        }

        $code = $state['error_code'] ? (int) $state['error_code'] : null;
        $failed = in_array($state['status'], ['failed', 'undelivered'], true);
        Texter::note($failed ? 'warning' : 'info', '[sms] Twilio status '.$sid.' → '.$to.': '.$state['status'].($code ? ' · error '.$code : '').' (sms:test)');

        $line = 'Outcome: '.$state['status'].($code ? ' · error '.$code : '');
        $failed ? $this->error($line) : $this->info($line);
        if ($code && isset(self::HINTS[$code])) {
            $this->line('  '.self::HINTS[$code]);
        } elseif ($state['status'] === 'sent') {
            $this->line('  Sent to the carrier; some carriers never confirm delivery. Check the phone.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** The SM… id of the text just sent, from the line Texter wrote. */
    private function lastSid($since): ?string
    {
        $file = storage_path('logs/twilio-'.now()->format('Y-m-d').'.log');
        if (! is_file($file)) {
            return null;
        }
        $lines = array_reverse(file($file));
        foreach ($lines as $l) {
            if (preg_match('/^\[([^\]]+)\].*Twilio took a text .* · (SM[0-9a-f]{32}) ·/', $l, $m) && $m[1] >= $since->format('Y-m-d H:i:s')) {
                return $m[2];
            }
        }

        return null;
    }

    /** @return array{status: string, error_code: ?int}|null */
    private function lookUp(string $sid): ?array
    {
        $c = config('services.twilio');
        [$user, $password] = filled($c['api_key'] ?? null) ? [$c['api_key'], $c['api_secret']] : [$c['sid'], $c['token']];

        try {
            $r = Http::withBasicAuth($user, $password)->timeout(15)
                ->get('https://api.twilio.com/2010-04-01/Accounts/'.$c['sid'].'/Messages/'.$sid.'.json');
        } catch (\Throwable) {
            return null;
        }

        return $r->successful() ? ['status' => (string) $r->json('status'), 'error_code' => $r->json('error_code')] : null;
    }
}
