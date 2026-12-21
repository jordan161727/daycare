<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The thing that actually sends a text.
 *
 * Two drivers. "log" is the default until the centre has an SMS account: the
 * text is written to the log and reported as delivered, so the whole of
 * Messages can be used and read without a number leaving the building.
 * "twilio" posts to Twilio's REST API with the account in config/services.
 *
 * Kept to one method on purpose: Messaging decides who, what and from which
 * line; this only carries it.
 */
class Texter
{
    /**
     * One line about a text, in laravel.log as before and in
     * storage/logs/twilio-YYYY-MM-DD.log with every other text (9 Dec 2026).
     */
    public static function note(string $level, string $line): void
    {
        Log::log($level, $line);
        if (app()->runningUnitTests()) {
            return; // tests never write into the real twilio.log
        }
        try {
            Log::channel('twilio')->log($level, $line);
        } catch (\Throwable) {
            // A log file that can't be written never stops a text.
        }
    }

    /**
     * A text carrying a secret — an invite's link. It goes to the parent as
     * written; the log driver writes $logBody (the link masked) instead, so
     * the secret never lands in the log (24 Nov 2026).
     */
    public function sendSecret(string $from, string $to, string $body, string $logBody): bool
    {
        if (config('daycare.messages.driver', 'log') === 'twilio') {
            return $this->twilio($from, $to, $body, []);
        }

        self::note('info', '[sms] '.$from.' → '.$to.': '.$logBody);

        return true;
    }

    /**
     * @param  list<string>  $mediaUrls  Public URLs of photos to attach (MMS).
     * @return bool Whether the provider took it.
     */
    public function send(string $from, string $to, string $body, array $mediaUrls = []): bool
    {
        $driver = config('daycare.messages.driver', 'log');

        if ($driver === 'twilio') {
            return $this->twilio($from, $to, $body, $mediaUrls);
        }

        self::note('info', '[sms] '.$from.' → '.$to.': '.$body.($mediaUrls ? ' ['.count($mediaUrls).' media]' : ''));

        return true;
    }

    private function twilio(string $from, string $to, string $body, array $mediaUrls): bool
    {
        $sid = config('services.twilio.sid');
        // An API key (SK…) and its secret if there is one, else the Auth Token.
        [$user, $password] = filled(config('services.twilio.api_key'))
            ? [config('services.twilio.api_key'), config('services.twilio.api_secret')]
            : [$sid, config('services.twilio.token')];

        if (blank($sid) || blank($user) || blank($password)) {
            self::note('warning', '[sms] Twilio is the driver but TWILIO_ACCOUNT_SID and an API key (TWILIO_API_KEY_SID / TWILIO_API_KEY_SECRET) or TWILIO_AUTH_TOKEN are not set; text to '.$to.' not sent.');

            return false;
        }

        $payload = ['From' => $from, 'To' => $to, 'Body' => $body];
        // Through the Messaging Service when there is one: Twilio applies its
        // sender pool and A2P 10DLC registration. From stays, so the parent
        // sees (and replies to) the line the conversation belongs to.
        if (filled(config('services.twilio.messaging_service'))) {
            $payload['MessagingServiceSid'] = config('services.twilio.messaging_service');
        }
        // Twilio reports back whether it was delivered (sms.status), on a
        // public https address only: it can't reach a laptop.
        if ($callback = self::statusCallback()) {
            $payload['StatusCallback'] = $callback;
        }

        // Twilio wants each photo as its own MediaUrl=…, not MediaUrl[0]=…,
        // which is what an array in a form would become.
        $form = http_build_query($payload, '', '&', PHP_QUERY_RFC3986);
        foreach ($mediaUrls as $url) {
            $form .= '&MediaUrl='.rawurlencode($url);
        }

        try {
            $response = Http::withBasicAuth($user, $password)
                ->withBody($form, 'application/x-www-form-urlencoded')
                ->timeout(20)
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json");

            // Twilio said no (a bad number, an unregistered sender, …): say
            // why in the log — its code and reason, never the text itself
            // (24 Nov 2026: a refusal left only "0 delivered" behind).
            if (! $response->successful()) {
                self::note('warning', '[sms] Twilio refused a text to '.$to.': HTTP '.$response->status()
                    .' · code '.($response->json('code') ?? '?').' · '.($response->json('message') ?? 'no reason given'));

                return false;
            }

            // Taken: what Twilio said, and what kind of text it was — never
            // the words (the log driver is for reading texts).
            self::note('info', '[sms] Twilio took a text '.$from.' → '.$to
                .' · '.($response->json('sid') ?? 'no sid').' · '.($response->json('status') ?? '?')
                .(isset($payload['MessagingServiceSid']) ? ' · via '.$payload['MessagingServiceSid'] : '')
                .(str_starts_with($body, 'URGENT:') ? ' · URGENT' : '')
                .($mediaUrls ? ' · '.count($mediaUrls).' photo'.(count($mediaUrls) === 1 ? '' : 's') : '')
                .' · '.mb_strlen($body).' chars');

            return true;
        } catch (\Throwable $e) {
            self::note('warning', '[sms] Twilio refused a text to '.$to.': '.$e->getMessage());

            return false;
        }
    }

    /** Where Twilio reports delivery: the live https address, or nowhere. */
    public static function statusCallback(): ?string
    {
        $url = route('sms.status');
        $host = (string) parse_url($url, PHP_URL_HOST);

        return str_starts_with($url, 'https://') && ! in_array($host, ['localhost', '127.0.0.1'], true) && ! str_ends_with($host, '.test') ? $url : null;
    }

    /**
     * "+17165550143" — what a provider wants; digits are what the record
     * keeps. Ten digits are a US/Canada number. A number written with its
     * own + and country code is kept as it is, and a Philippine mobile
     * written the local way (0928 455 3960) becomes +63 928 455 3960.
     */
    public static function e164(?string $phone): ?string
    {
        $raw = trim((string) $phone);
        $digits = preg_replace('/\D+/', '', $raw);

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($raw, '+')) {
            return '+'.$digits;
        }

        if (strlen($digits) === 11 && str_starts_with($digits, '09')) {
            return '+63'.substr($digits, 1);
        }

        if (strlen($digits) === 10) {
            $digits = '1'.$digits;
        }

        return '+'.$digits;
    }
}
