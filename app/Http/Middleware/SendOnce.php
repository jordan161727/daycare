<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * One click, one send (15 Dec 2026, QA: an announcement went out twice).
 *
 * On every route that sends something to families — announcements, replies,
 * invites, invite codes — a second identical request is not run again:
 *
 *  - When the page sends a one-time key (the X-Idempotency-Key header, or an
 *    `_idem` form field), that key is held for 10 minutes.
 *  - And, key or no key, the same person sending the same thing to the same
 *    place within 30 seconds counts as the same send (QA round 7, B-06: a
 *    page that made a fresh key per press still sent the words twice).
 *
 * The duplicate gets the first send's answer back, so the page shows what it
 * would have shown. If the first send is still running it gets a 409 instead.
 * A refused send (4xx/5xx) is forgotten straight away, so it can be retried.
 */
class SendOnce
{
    public const KEY_TTL = 600;

    public const SAME_TTL = 30;

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)) {
            return $next($request);
        }

        // Every key this send answers to — the page's key, then the words —
        // each held for its own time. Any one already held is a repeat.
        $held = [];
        foreach ($this->keysFor($request) as [$key, $ttl]) {
            $lock = Cache::lock('send-once:lock:'.$key, $ttl);

            if (! $lock->get()) {
                foreach ($held as [$other]) {
                    $other->forceRelease();
                }

                return $this->replay($request, $key);
            }

            $held[] = [$lock, $key, $ttl];
        }

        $response = $next($request);

        if ($this->refused($request, $response)) {
            foreach ($held as [$lock, $key]) {
                $lock->forceRelease();
                Cache::forget('send-once:done:'.$key);
            }

            return $response;
        }

        foreach ($held as [, $key, $ttl]) {
            Cache::put('send-once:done:'.$key, $this->remember($response), $ttl);
        }

        return $response;
    }

    /**
     * Nothing went out: an error status, or a page sent back with an error
     * ("Nobody can use the app for Adyan yet — fix that first.") or with
     * form errors. Forgotten, so the fixed send isn't taken for a repeat.
     */
    private function refused(Request $request, Response $response): bool
    {
        if ($response->getStatusCode() >= 400) {
            return true;
        }

        if ($response instanceof RedirectResponse && $request->hasSession()) {
            return $request->session()->has('error') || $request->session()->has('errors');
        }

        return false;
    }

    /** @return list<array{0: string, 1: int}> */
    private function keysFor(Request $request): array
    {
        $who = $request->user()?->getAuthIdentifier() ?? $request->ip();
        $where = $request->route()?->getName() ?? $request->path();
        $params = $request->route()?->parameters() ?? [];
        $params = array_map(fn ($p) => is_object($p) && method_exists($p, 'getKey') ? $p->getKey() : $p, $params);

        $given = $request->header('X-Idempotency-Key') ?: $request->input('_idem');

        $input = $request->except(['_token', '_idem']);
        ksort($input);
        $same = [sha1($who.'|'.$where.'|'.json_encode($params).'|'.json_encode($input)), self::SAME_TTL];

        if (is_string($given) && $given !== '') {
            return [[sha1($who.'|'.$where.'|'.json_encode($params).'|'.substr($given, 0, 100)), self::KEY_TTL], $same];
        }

        return [$same];
    }

    private function remember(Response $response): array
    {
        if ($response instanceof RedirectResponse) {
            return ['redirect' => $response->getTargetUrl()];
        }

        return [
            'status' => $response->getStatusCode(),
            'body' => $response->getContent(),
            'type' => $response->headers->get('Content-Type'),
        ];
    }

    private function replay(Request $request, string $key): Response
    {
        $done = Cache::get('send-once:done:'.$key);

        if (isset($done['redirect'])) {
            return redirect()->to($done['redirect'])->with('success', 'Already sent — it went out once.');
        }

        if (is_array($done)) {
            return response($done['body'], $done['status'])
                ->header('Content-Type', $done['type'] ?: 'application/json')
                ->header('X-Send-Once', 'replayed');
        }

        $message = 'Already sending — wait a moment.';

        return $request->expectsJson() || $request->is('api/*')
            ? new JsonResponse(['message' => $message, 'status' => 'duplicate'], 409)
            : back()->with('error', $message);
    }
}
