<?php

namespace App\Http\Controllers;

use App\Models\ChildPerson;
use App\Models\ParentInvite;
use App\Services\ParentOnboarding;

/**
 * The page a parent's invite text links to (24 Nov 2026): /invite/<token>.
 *
 * Public — no sign-in — and read-only: looking at it never uses the link
 * and makes no account. The link is used when the parent signs in to the
 * app (ParentOnboarding::activate). Rate-limited in routes/web.php.
 */
class InviteController extends Controller
{
    public function show(string $token, ParentOnboarding $onboarding)
    {
        ['status' => $status, 'invite' => $invite] = $onboarding->validateInviteToken($token);

        // Expired and cancelled read the same to a parent; a link nobody
        // knows says no more than that.
        $state = match ($status) {
            ParentInvite::VALID => 'valid',
            ParentInvite::USED => 'used',
            default => 'expired',
        };

        $child = $invite?->child;
        $link = $state === 'valid' ? ChildPerson::where('child_id', $invite->child_id)->where('person_id', $invite->person_id)->first() : null;

        return response()->view('invite.show', [
            'state' => $state,
            'centre' => config('daycare.company.name'),
            'centrePhone' => config('daycare.company.phone'),
            'appStore' => config('daycare.parent_app.app_store_url'),
            'playStore' => config('daycare.parent_app.play_store_url'),
            'child' => $state === 'valid' ? $child : null,
            'relationship' => $link?->relationship ? mb_strtolower($link->relationship) : 'contact',
            'phoneEnd' => $state === 'valid' ? substr($invite->phone, -4) : null,
            'expiresAt' => $state === 'valid' ? $invite->expires_at->timezone(config('app.timezone')) : null,
        ], $status === ParentInvite::NOT_FOUND ? 404 : 200)
            // A link page is never kept by a cache or a shared browser.
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
