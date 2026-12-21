<?php

namespace Tests;

use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Support\Collection;
use Laravel\Dusk\Browser;
use Laravel\Dusk\TestCase as BaseTestCase;
use PHPUnit\Framework\Attributes\BeforeClass;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Browser tests run in a world of their own (QA automation, Dec 2026):
 *
 *  - a SQLite file, storage/dusk/dusk.sqlite, that the tests and the app
 *    server share — never the MySQL database in .env (guarded below);
 *  - an app server on 127.0.0.1:8124 that these tests start and stop, with
 *    texts, pushes and mail all on "log";
 *  - no .env.dusk file, so `php artisan dusk` never swaps the real .env.
 *
 * Settings live in phpunit.dusk.xml. Jordan's own server on :8000 is left
 * alone.
 */
abstract class DuskTestCase extends BaseTestCase
{
    public const PORT = 8124;

    /**
     * Kept when DatabaseTruncation empties the tables between tests: the
     * reference list a migration fills (the twelve health codes). Without it
     * every test after the first has no "0 · Normal" and no child can be
     * signed in.
     *
     * @var array<int, string>
     */
    protected $exceptTables = ['migrations', 'symptom_codes'];

    private static ?Process $server = null;

    /** What phpunit.dusk.xml sets, plus the database file. */
    private const ENV_KEYS = ['APP_ENV', 'APP_DEBUG', 'APP_URL', 'DB_CONNECTION', 'DB_DATABASE', 'DB_URL', 'CACHE_STORE', 'SESSION_DRIVER',
        'QUEUE_CONNECTION', 'MAIL_MAILER', 'MAIL_SENDER', 'DAYCARE_SMS_DRIVER', 'PARENT_APP_PUSH_DRIVER', 'TWILIO_ACCOUNT_SID',
        'TWILIO_API_KEY_SID', 'TWILIO_API_KEY_SECRET', 'TWILIO_AUTH_TOKEN', 'MAILTRAP_API_TOKEN', 'BCRYPT_ROUNDS', 'LOG_CHANNEL'];

    public static function databasePath(): string
    {
        return dirname(__DIR__).DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'dusk'.DIRECTORY_SEPARATOR.'dusk.sqlite';
    }

    #[BeforeClass]
    public static function prepare(): void
    {
        static::useDuskDatabase();

        if (! static::runningInSail()) {
            static::startChromeDriver(['--port=9515']);
        }

        static::startAppServer();
    }

    public function createApplication()
    {
        static::useDuskDatabase();

        $app = parent::createApplication();

        // The one thing that must never happen: a browser test wiping the
        // real database. Stop before any trait can migrate or truncate.
        $db = $app['config']->get('database.connections.'.$app['config']->get('database.default'));
        if ($app['config']->get('database.default') !== 'sqlite' || realpath($db['database'] ?? '') !== realpath(static::databasePath())) {
            throw new RuntimeException('Dusk refused to start: the database is not storage/dusk/dusk.sqlite.');
        }

        return $app;
    }

    /** Point this process (and the server it starts) at the throwaway SQLite file. */
    protected static function useDuskDatabase(): void
    {
        $path = static::databasePath();
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        if (! is_file($path)) {
            touch($path);
        }

        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $path] as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
        }

        // `php artisan dusk` loads the real .env into its own environment, and
        // this process inherits it in $_SERVER — which Laravel reads before
        // $_ENV. PHPUnit's forced values only reach $_ENV/getenv, so copy
        // them across, or APP_ENV would still say production.
        foreach (self::ENV_KEYS as $key) {
            $value = $_ENV[$key] ?? getenv($key);
            if ($value !== false && $value !== null) {
                $_SERVER[$key] = $value;
            }
        }
    }

    protected static function startAppServer(): void
    {
        if (self::$server?->isRunning()) {
            return;
        }

        $busy = @fsockopen('127.0.0.1', self::PORT, $errno, $errstr, 0.5);
        if ($busy) {
            fclose($busy);
            throw new RuntimeException('Port '.self::PORT.' is already in use. Stop whatever is on it; the browser tests start their own server there.');
        }

        static::refuseStaleViteHotFile();

        // Everything phpunit.dusk.xml set, handed to the server explicitly
        // (artisan serve --no-reload passes the environment through as is).
        $env = [];
        foreach (self::ENV_KEYS as $key) {
            $env[$key] = (string) ($_ENV[$key] ?? getenv($key) ?: '');
        }

        self::$server = new Process(
            [PHP_BINARY, 'artisan', 'serve', '--host=127.0.0.1', '--port='.self::PORT, '--no-reload'],
            dirname(__DIR__),
            $env,
        );
        self::$server->setTimeout(null);
        self::$server->start();

        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $up = @fsockopen('127.0.0.1', self::PORT, $errno, $errstr, 0.5);
            if ($up) {
                fclose($up);
                register_shutdown_function(fn () => self::$server?->stop(3));

                return;
            }
            usleep(200_000);
        }

        throw new RuntimeException('The Dusk app server did not start on :'.self::PORT.': '.self::$server->getErrorOutput());
    }

    /**
     * public/hot makes every page load its CSS/JS from the Vite dev server.
     * That is fine while `npm run dev` is running; a hot file left behind by
     * one that stopped makes every page blank, so say so instead.
     */
    protected static function refuseStaleViteHotFile(): void
    {
        $hot = dirname(__DIR__).'/public/hot';
        if (! is_file($hot)) {
            return;
        }

        $url = rtrim(trim((string) file_get_contents($hot)), '/').'/@vite/client';
        $context = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);
        if (@file_get_contents($url, false, $context) === false) {
            throw new RuntimeException('public/hot points at a Vite dev server that is not running. Start `npm run dev`, or delete public/hot to use the built assets.');
        }
    }

    protected function driver(): RemoteWebDriver
    {
        $options = (new ChromeOptions)->addArguments(collect([
            $this->shouldStartMaximized() ? '--start-maximized' : '--window-size=1440,1000',
            '--disable-search-engine-choice-screen',
            '--disable-smooth-scrolling',
        ])->unless($this->hasHeadlessDisabled(), function (Collection $items) {
            return $items->merge([
                '--disable-gpu',
                '--headless=new',
            ]);
        })->all());

        return RemoteWebDriver::create(
            $_ENV['DUSK_DRIVER_URL'] ?? env('DUSK_DRIVER_URL') ?? 'http://localhost:9515',
            DesiredCapabilities::chrome()->setCapability(
                ChromeOptions::CAPABILITY, $options
            )
        );
    }

    /** A Chrome DevTools Protocol command on this browser (network, emulation, print). */
    protected function cdp(Browser $browser, string $command, array $params = []): mixed
    {
        return $browser->driver->executeCustomCommand(
            '/session/:sessionId/goog/cdp/execute',
            'POST',
            ['cmd' => $command, 'params' => (object) $params],
        );
    }

    /** Emulate a phone or tablet: CSS viewport, pixel ratio, touch and a mobile user agent. */
    protected function emulateDevice(Browser $browser, int $width, int $height, float $scale, bool $mobile, string $userAgent): void
    {
        $this->cdp($browser, 'Emulation.setDeviceMetricsOverride', [
            'width' => $width, 'height' => $height, 'deviceScaleFactor' => $scale, 'mobile' => $mobile,
        ]);
        $this->cdp($browser, 'Emulation.setTouchEmulationEnabled', ['enabled' => true, 'maxTouchPoints' => 5]);
        $this->cdp($browser, 'Emulation.setUserAgentOverride', ['userAgent' => $userAgent]);
    }

    /** How far the page can scroll sideways, in CSS pixels (0 = no horizontal scroll). */
    protected function horizontalOverflow(Browser $browser): int
    {
        return (int) $browser->script('return Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - document.documentElement.clientWidth;')[0];
    }
}
