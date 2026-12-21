<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerateInvitationRequest;
use App\Models\Child;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Services\AppParent;
use App\Services\InvitationService;
use App\Services\Messaging;
use App\Services\ParentAppRoster;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Invite codes on the Family app page (25 Nov 2026, "Option C"): make one,
 * show it, make a new one, stop it, print slips. Director only — the routes
 * sit in the role:admin group. The work is App\Services\InvitationService.
 *
 * The page's buttons ask for JSON and get the child's row drawn again (as
 * ParentAppPageController::rowAnswer does) plus the code for the modal.
 */
class InvitationController extends Controller
{
    public function __construct(private InvitationService $codes) {}

    /**
     * "Make app parent" / "Invite code" on a child's Pick-up & contacts
     * (Jordan, 10 Dec 2026 — as it worked before the new record page): makes
     * this person the App parent, on every record the child is kept as, and
     * answers with the code they join the app with — the one still working
     * if there is one, otherwise a new one. JSON only; the page pops it up.
     */
    public function forPerson(Request $request, Child $child, Person $person)
    {
        $user = $request->user();
        $records = ParentAppRoster::rowFor(app(ParentAppRoster::class)->rows(), $child->id)['child']['records'] ?? [$child->id];
        $picked = AppParent::of(AppParent::linksOf($child->id))['link']?->person_id === $person->id;
        $said = null;

        if (! $picked) {
            try {
                AppParent::set($child, $person, $user);
            } catch (\DomainException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            foreach (Child::whereIn('id', array_diff($records, [$child->id]))->get() as $record) {
                try {
                    AppParent::set($record, $person, $user);
                } catch (\DomainException) {
                    // Not on that record, or restricted there: leave it as it is.
                }
            }
            $said = $person->name.' is now the app parent for '.$child->first_name.'.';
        }

        if (Messaging::onApp($person)) {
            return response()->json(['message' => trim($said.' '.$person->name.' already uses the app — no code needed.'), 'invite' => null]);
        }

        $invite = ParentInvite::codes()->active()->where('person_id', $person->id)->whereIn('child_id', $records)->latest('id')->first();

        if (! $invite) {
            try {
                $invite = $this->codes->generate($child, $person, $user);
            } catch (\DomainException $e) {
                return response()->json(['message' => trim($said.' '.$e->getMessage()), 'invite' => null], $said ? 200 : 422);
            }
        }

        return response()->json(['message' => $said, 'invite' => $this->payload($invite)]);
    }

    /** "Generate invite code" / "Use a code instead". */
    public function store(GenerateInvitationRequest $request)
    {
        $child = Child::findOrFail($request->integer('child_id'));
        $person = Person::findOrFail($request->integer('person_id'));

        try {
            $invite = $this->codes->generate($child, $person, $request->user());
        } catch (\DomainException $e) {
            return $this->refuse($request, $e->getMessage());
        }

        return $this->answer($request, $invite, 'Invite code ready for '.$person->name.'.');
    }

    /**
     * "Generate codes for selected": one code each, skipping a child still
     * needing a choice, a grown-up already on the app, one with a live code,
     * and the Test Parent.
     */
    public function bulk(Request $request)
    {
        $data = $request->validate([
            'child_ids' => ['required', 'array', 'max:500'],
            'child_ids.*' => ['integer'],
        ]);

        $rows = app(ParentAppRoster::class)->rows();
        $made = [];
        $skipped = 0;
        $seen = [];

        foreach (array_unique($data['child_ids']) as $id) {
            $row = ParentAppRoster::rowFor($rows, (int) $id);
            $key = $row['child']['id'] ?? null;

            if ($row === null || isset($seen[$key]) || ! $row['contact']
                || ! in_array($row['task'], ['ready', 'nudge', 'nocell', 'short', 'expired'], true)
                || ParentAppPageController::isTest($row['name'])) {
                $skipped++;

                continue;
            }
            $seen[$key] = true;

            try {
                $made[] = $this->codes->generate(Child::find($key), $row['contact'], $request->user());
            } catch (\DomainException) {
                $skipped++;
            }
        }

        $said = (count($made) === 0 ? 'No codes made' : count($made).' invite '.Str::plural('code', count($made)).' made')
            .($skipped > 0 ? ' · '.$skipped.' skipped' : '').'.';

        if (! $request->wantsJson()) {
            return back()->with(count($made) ? 'success' : 'error', $said);
        }

        $page = app(ParentAppPageController::class);
        $rows = app(ParentAppRoster::class)->rows();
        $dupeOf = ParentAppPageController::dupeIndex(ParentAppRoster::duplicates($rows));
        $counts = ParentAppRoster::counts($rows);

        return response()->json([
            'message' => $said,
            'made' => count($made),
            'skipped' => $skipped,
            'codeIds' => array_map(fn ($i) => $i->id, $made),
            'rows' => collect($made)->map(function (ParentInvite $i) use ($rows, $dupeOf) {
                $row = ParentAppRoster::rowFor($rows, $i->child_id);

                return $row ? [
                    'lan' => $row['child']['lan'],
                    'row' => ParentAppPageController::lite($row),
                    'html' => view('parent-app._row', ['row' => $row, 'just' => null, 'dupeOf' => $dupeOf])->render(),
                ] : null;
            })->filter()->values(),
            'waiting' => $rows->where('state', ParentAppRoster::NEVER)->pluck('person_id')->unique()->count(),
            'needsFix' => $counts['fixable'],
        ]);
    }

    /** "Show code": the code, its link and message, for the modal. */
    public function show(ParentInvite $invite)
    {
        abort_unless($invite->isCode(), 404);

        return response()->json(['invite' => $this->payload($invite)]);
    }

    public function regenerate(Request $request, ParentInvite $invite)
    {
        abort_unless($invite->isCode(), 404);

        try {
            $new = $this->codes->regenerate($invite, $request->user());
        } catch (\DomainException $e) {
            return $this->refuse($request, $e->getMessage());
        }

        return $this->answer($request, $new, 'New code made — the old one no longer works.');
    }

    public function destroy(Request $request, ParentInvite $invite)
    {
        abort_unless($invite->isCode(), 404);

        $this->codes->revoke($invite, $request->user());
        $said = 'Code stopped — it no longer works.';

        return $request->wantsJson()
            ? app(ParentAppPageController::class)->rowAnswer($invite->child, $said)
            : back()->with('success', $said);
    }

    /** One slip, printed. */
    public function print(ParentInvite $invite)
    {
        abort_unless($invite->isCode(), 404);

        return $this->sheet(self::slips([$invite->id]));
    }

    /** "Print codes for selected": ?ids=1,2,3 — codes still working, six a page. */
    public function printBulk(Request $request)
    {
        return $this->sheet(self::slips(self::ids((string) $request->query('ids', ''))));
    }

    private function sheet(array $slips)
    {
        return response()->view('parent-app.codes', [
            'slips' => $slips,
            'printedOn' => now(config('app.timezone'))->format('D, M j'),
        ])->header('Cache-Control', 'no-store, private');
    }

    /** "1,2, 3" → [1, 2, 3], at most 300. */
    public static function ids(string $list): array
    {
        return array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', $list))))), 0, 300);
    }

    /**
     * What a printed slip shows, for codes that still work — a stopped,
     * used or expired code isn't printed.
     *
     * @param  list<int>  $ids
     * @return list<array<string, string>>
     */
    public static function slips(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return ParentInvite::codes()->active()->whereIn('id', $ids)->with(['child', 'person'])->get()
            // Rooms in the order the centre walks them, then by name.
            ->sortBy(fn ($i) => [array_search($i->child->classroom, ParentAppPageController::ROOMS, true) === false ? 99 : array_search($i->child->classroom, ParentAppPageController::ROOMS, true), $i->child->first_name])
            ->map(fn (ParentInvite $i) => [
                'room' => self::roomName($i->child->classroom),
                'grownUp' => Str::before((string) $i->person->name, ' '),
                'child' => $i->child->first_name,
                'code' => $i->formatted_code,
                'qr' => ParentAppPageController::qr(InvitationService::link($i)),
                'expires' => $i->expires_at->timezone(config('app.timezone'))->format('D, M j'),
                'base' => preg_replace('#^https?://#', '', InvitationService::joinBase()),
            ])->values()->all();
    }

    /** What the invite code modal shows. */
    private function payload(ParentInvite $invite): array
    {
        $invite->loadMissing(['child', 'person']);
        $child = $invite->child;
        $records = count(ParentAppRoster::rowFor(app(ParentAppRoster::class)->rows(), $child->id)['child']['records'] ?? [1]);
        $link = InvitationService::link($invite);
        $expires = $invite->expires_at->timezone(config('app.timezone'));
        $base = InvitationService::joinBase();

        return [
            'id' => $invite->id,
            'status' => $invite->status,
            'code' => $invite->formatted_code,
            'link' => $link,
            'expires' => $expires->format('D, M j'),
            'title' => $invite->person->name.' for '.$child->first_name,
            'sub' => self::roomName($child->classroom)
                .($records > 1 ? ' · Covers '.($records === 2 ? 'both' : 'all '.$records).' of '.$child->first_name.'’s records' : ''),
            'message' => 'Hi '.Str::before((string) $invite->person->name, ' ').', join '.$child->first_name.'’s '.config('daycare.parent_app.name').' app: '
                .$link.' or enter code '.$invite->formatted_code.' at '.preg_replace('#^https?://#', '', $base).'. Expires '.$expires->format('D, M j').'.',
            'qr' => ParentAppPageController::qr($link),
            'urls' => [
                'print' => route('parent-app.invitations.print', $invite),
                'regenerate' => route('parent-app.invitations.regenerate', $invite),
                'revoke' => route('parent-app.invitations.destroy', $invite),
            ],
        ];
    }

    private static function roomName(?string $room): string
    {
        return $room === 'PreK' ? 'Pre-K' : ($room ?: 'No room');
    }

    private function answer(Request $request, ParentInvite $invite, string $said)
    {
        if (! $request->wantsJson()) {
            return back()->with('success', $said.' Code: '.$invite->formatted_code);
        }

        return app(ParentAppPageController::class)->rowAnswer($invite->child, $said, null, ['invite' => $this->payload($invite)]);
    }

    private function refuse(Request $request, string $message)
    {
        return $request->wantsJson()
            ? response()->json(['message' => $message], 422)
            : back()->with('error', $message);
    }
}
