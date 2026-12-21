<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Email on your machine (Mailpit)

On a development machine, AngelNest never sends real email. The local database is often a copy of production, so a test reset could otherwise land in a real staff member's inbox. Instead, [Mailpit](https://mailpit.axllent.org) catches every email and shows it in a web inbox.

**Start Mailpit**

- **Laragon:** Menu → Mail → Mailpit (if it isn't already running), or run `C:\laragon\bin\mailpit\<version>\mailpit.exe`.
- **Anywhere else:** install it from mailpit.axllent.org and run `mailpit`.

It listens for mail on `127.0.0.1:1025` and shows the inbox at **http://127.0.0.1:8025**.

**Point AngelNest at it** in `.env`, then run `php artisan config:clear`:

```
MAIL_MAILER=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=1025
MAIL_SCHEME=smtp
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_SENDER=smtp
```

If you can't run Mailpit, set `MAIL_MAILER=log` (and `MAIL_SENDER=smtp`). Each email is then written to `storage/logs/laravel.log`, and you copy the link out of the log.

**Try Forgot password?**

1. Open http://127.0.0.1:8000/login → **Forgot password?**, type a test account's address (for example `teacher.test@angelnest.test`), and press **Email me a link**.
2. Open http://127.0.0.1:8025. The email "Reset your AngelNest password", from *Little Angels Day Care Center (AngelNest)*, is at the top. Press **Choose a new password**.
3. After saving, a second email arrives: "Your AngelNest password was changed".

The link is built on `APP_URL`, so keep `APP_URL=http://127.0.0.1:8000` locally. A link works once, for `PASSWORD_RESET_EXPIRE_MINUTES` (60 by default). Asking again replaces it.

On production, the real mailbox goes in the same `MAIL_*` values; nothing about the mail server is hard-coded.

## Automated QA tests

Scenario tests from the QA list, named after their IDs (`test_M01_…`, `test_SC05_…`). None of them can message anyone: texts, app pushes and emails are caught in memory (`tests/Concerns/FakesOutbound.php`), and test children, families and staff come from the factories in `database/factories`.

**Feature tests** (`tests/Feature/QA`, in-memory database, about 10 seconds):

```
php artisan test --filter=QA
```

**Browser tests** (`tests/Browser/QA`, Laravel Dusk with Chrome):

```
php artisan dusk tests/Browser/QA
```

- They start their own copy of the app on `127.0.0.1:8124` against a throwaway SQLite file, `storage/dusk/dusk.sqlite`, and stop it afterwards. They refuse to run against any other database, and they never touch `.env` (there is deliberately no `.env.dusk`). Settings are in `phpunit.dusk.xml`.
- Keep port 8124 free. If `public/hot` exists, `npm run dev` must be running; otherwise delete `public/hot`.
- ChromeDriver has to match Chrome. After Chrome updates, run `php artisan dusk:chrome-driver --detect`.
- Failure screenshots go to `tests/Browser/screenshots`. The attendance PDF from DA-07 is saved to `tests/Browser/output/DA-07-attendance-week.pdf`.
- Phone and iPad tests use Chrome's device emulation. They catch layout and touch problems, but Chrome isn't Safari, so check real iPhones and iPads too.

### Browser tests on Safari

Safari can only be driven on a Mac:

1. In Safari, open Settings → Advanced and tick "Show features for web developers". Then choose Develop → Allow Remote Automation.
2. In Terminal, run `safaridriver --enable` once and type the Mac password.
3. Start the driver: `safaridriver -p 9515`.
4. Run the browser tests with `DUSK_DRIVER_URL=http://localhost:9515`. The tests then need a `driver()` that asks for Safari (`DesiredCapabilities::safari()`) instead of Chrome. That switch isn't written yet, because there is no Mac to try it on.

Safari ignores the Chrome-only parts: device emulation, the offline switch in SY-05 and the PDF in DA-07. On Safari, run the core flows (sign in, attendance sign in/out, add child, kiosk PIN, DSS edit) and check the layout by eye.

## Email (Mailtrap)

AngelNest sends the "temporary password" email (staff profile → **Send a new temporary password**) through the Mailtrap HTTP API. The code is in `app/Services/Mail/`, and the wording is in `resources/mail/temp-password-email.html` and `.txt`. The new-teacher welcome email still goes over the SMTP settings (`MAIL_MAILER` and the related settings).

**Getting the token and inbox ID**

1. Sign in at [mailtrap.io](https://mailtrap.io).
2. **API token:** Settings → API Tokens → Add Token. Give it access to the Sandbox inbox and, for live mode, to the sending domain. Copy it into `MAILTRAP_API_TOKEN`.
3. **Inbox ID:** Sandboxes → open the inbox. The number in the page address (`.../inboxes/1234567/messages`) is the ID. Put it in `MAILTRAP_INBOX_ID`.
4. Run `php artisan config:clear` (or `config:cache` on the server) after editing `.env`.

```
MAILTRAP_API_TOKEN=your-token
MAILTRAP_INBOX_ID=1234567
MAIL_MODE=sandbox
MAIL_FROM=no-reply@angelnest.test
MAIL_FROM_NAME=AngelNest
```

If the token is missing, or sandbox mode has no inbox ID, the button refuses with "Email is not set up on this site yet". Nothing changes, and the full reason is in `storage/logs/laravel.log`.

**Sandbox vs live**

- `MAIL_MODE=sandbox` (the default) posts every email to the test inbox. Nobody real receives anything, so this is the right mode for local and staging copies with real staff addresses in them.
- `MAIL_MODE=live` delivers for real. First add and verify the centre's sending domain in Mailtrap (Sending Domains → DNS records). Then set `MAIL_FROM` to an address on that domain, because Mailtrap refuses any other From address. `MAILTRAP_INBOX_ID` is ignored in live mode.

**Checking emails**

- Sandbox: Mailtrap → Sandboxes → your inbox. Each email shows with its HTML, text, and headers.
- Live: Mailtrap → Email Logs. Filter by category `temp-password`.
- AngelNest's own log records each send as `[mail] temp-password sent` (or `refused` / `not sent`) with the masked address and HTTP status. The email body is never logged, because it contains the password.

A temporary password expires after `DAYCARE_TEMP_PASSWORD_HOURS` (72 by default). After that the sign-in form refuses it, and the director sends another.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
