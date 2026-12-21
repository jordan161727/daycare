<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\StaffNotices;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The bell in the top bar (Dec 2026): parents' messages, the calendar and
 * children's birthdays, each for the staff it concerns
 * (App\Services\StaffNotices). The office sees everything; a teacher, their
 * own rooms.
 */
class NotificationController extends Controller
{
    /** How many lines the bell lists. */
    private const SHOWN = 15;

    /** What the navbar bell starts with: the newest notices and the unread count. */
    public static function forBell(?User $user): array
    {
        if (! self::rings($user)) {
            return ['show' => false, 'items' => [], 'unread' => 0];
        }
        // Before `php artisan migrate` has made its table the bell is still
        // there, just empty, rather than missing.
        if (! StaffNotices::ready()) {
            return ['show' => true, 'items' => [], 'unread' => 0];
        }

        // The morning notices, written on the first page of the day if the
        // scheduler has not already done it. Once a day per centre.
        $today = Carbon::today();
        Cache::remember('notices:morning:'.$today->toDateString(), $today->copy()->endOfDay(), function () use ($today) {
            rescue(fn () => app(StaffNotices::class)->morning($today), null, false);

            return true;
        });

        return ['show' => true] + self::summary($user);
    }

    /** The bell asks again every minute, so a parent's message shows without a reload. */
    public function index(Request $request)
    {
        abort_unless(self::rings($request->user()), 404);
        if (! StaffNotices::ready()) {
            return response()->json(['items' => [], 'unread' => 0]);
        }

        return response()->json(self::summary($request->user()));
    }

    /** Open one notice: it is read, and you land where it points. */
    public function open(Request $request, string $id)
    {
        $notice = $request->user()->notifications()->whereKey($id)->firstOrFail();
        $notice->markAsRead();

        $url = (string) ($notice->data['url'] ?? '');

        return redirect()->to(str_starts_with($url, url('/')) || str_starts_with($url, '/') ? $url : route('dashboard'));
    }

    public function readAll(Request $request)
    {
        if (StaffNotices::ready()) {
            $request->user()->unreadNotifications()->update(['read_at' => now()]);
        }

        return $request->expectsJson() ? response()->json(['ok' => true]) : back();
    }

    private static function rings(?User $user): bool
    {
        return $user && in_array($user->role, ['admin', 'teacher'], true) && ! $user->isLimitedLogin();
    }

    /** @return array{items: array<int, array<string, mixed>>, unread: int} */
    private static function summary(User $user): array
    {
        return [
            'items' => $user->notifications()->latest()->limit(self::SHOWN)->get()
                ->map(fn (DatabaseNotification $n) => self::row($n))->values()->all(),
            'unread' => $user->unreadNotifications()->count(),
        ];
    }

    private static function row(DatabaseNotification $n): array
    {
        $icon = (string) ($n->data['icon'] ?? '🔔');

        return [
            'id' => $n->id,
            'kind' => (string) ($n->data['kind'] ?? 'notice'),
            'icon' => $icon,
            // Birthday titles carry their cake; the bell shows it beside the line.
            'title' => trim(str_replace($icon, '', (string) ($n->data['title'] ?? 'Notice'))),
            'detail' => (string) ($n->data['detail'] ?? ''),
            'ago' => $n->created_at?->diffForHumans(short: true) ?? '',
            'unread' => $n->read_at === null,
            'href' => route('notifications.open', $n->id),
        ];
    }
}
