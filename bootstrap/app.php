<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // HSTS, framing, sniffing, referrer, permissions and the CSP — on
        // every response, pages, API and errors alike (QA #44).
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        // Every page is read fresh: no browser, back/forward or host cache
        // may hand back a roster as it was before the last correction.
        // A Kitchen or Chores login reaches its own pages and nothing else
        // that needs a sign-in. See LimitLoginType for the allow-list.
        // BumpLiveSync: every save tells the open screens to catch up
        // (App\Services\LiveSync).
        // EndSessionsAfterPasswordChange: a new password signs out every other
        // session, whatever the session driver.
        $middleware->web(append: [\App\Http\Middleware\EndSessionsAfterPasswordChange::class, \App\Http\Middleware\SignOutInactiveStaff::class, \App\Http\Middleware\FreshPages::class, \App\Http\Middleware\RequireWorkspace::class, \App\Http\Middleware\BumpLiveSync::class, \App\Http\Middleware\KeepFlashThroughBackgroundRequests::class]);
        // The parent app's API too: the live host's LiteSpeed cache must
        // never hand one parent's conversations to the next — and an
        // absence or pick-up a parent reports moves the staff screens on.
        $middleware->api(append: [\App\Http\Middleware\FreshPages::class, \App\Http\Middleware\BumpLiveSync::class]);

        // A parent's reply arrives from the SMS provider, which holds no
        // session and no token. The route checks the provider's own
        // signature instead — see MessageController::inbound().
        $middleware->validateCsrfTokens(except: ['sms/inbound', 'sms/status']);

        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureUserHasRole::class,
            // The workspace picked at sign-in (App\Services\StaffRoles).
            'workspace' => \App\Http\Middleware\EnsureWorkspace::class,
            'password.change' => \App\Http\Middleware\RequirePasswordChange::class,
            // Every export: a file the browser must fetch afresh each time.
            'never-cached' => \App\Http\Middleware\NeverCached::class,
            // The parent app's routes: a parent's token only. See routes/api.php.
            'parent' => \App\Http\Middleware\EnsureParent::class,
            // Anything sent to families: a double click sends once. See SendOnce.
            'send-once' => \App\Http\Middleware\SendOnce::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The parent app always gets JSON back — a 401, a 404, a validation
        // error — even when it forgets the Accept header, never a login page.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // A dead CSRF token here means a page was left open, not an attack.
        // Send people back to the form they were filling in, with their answers
        // and a plain explanation, instead of Laravel's bare "Page Expired".
        //
        // Matched on the status, not on TokenMismatchException: the framework
        // has already turned it into a 419 HttpException by the time render
        // callbacks run, so a typed callback would never fire.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() !== 419) {
                return null;
            }

            $message = 'Your session timed out because the page sat open for a while. Please try again.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 419);
            }

            return redirect()->back()
                ->withInput(collect($request->input())->except(['_token', 'password', 'password_confirmation'])->all())
                ->with('error', $message);
        });
    })->create();
