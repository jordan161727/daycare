<?php

namespace App\Http\Controllers;

use App\Models\Child;
use App\Models\ParentInvite;
use App\Models\Person;
use App\Services\AppParent;
use App\Services\AuditTrail;
use App\Services\ParentAppRoster;
use App\Services\ParentOnboarding;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The Family app page (24 Nov 2026; "Parent app" until the 25 Nov redesign):
 * one row a child — who its app grown-up is, whether they're on AngelNest,
 * and the next step when nobody can be. Director only: the routes sit in the
 * role:admin group.
 *
 * The page's buttons ask for JSON and get the child's row drawn again, so a
 * pick turns the row into "Ready to invite" and an invite into "Invited"
 * without a reload. Without JavaScript the same forms redirect back.
 */
class ParentAppPageController extends Controller
{
    /** The rooms in the order the centre walks them; any other room after. */
    public const ROOMS = ['Infant', 'Toddler', 'Transition', 'PreK', 'UPK-4', 'School Age'];

    /**
     * "What needs doing" — the chips that filter the list (25 Nov 2026, with
     * invite codes). "Number too short" also takes a number that isn't a US
     * cell; ready-to-invite rows show under All families.
     */
    public const TASKS = [
        'all' => 'All families',
        'choose' => 'Needs a choice',
        'nocell' => 'No cell number',
        'short' => 'Number too short',
        'code' => 'Code shared, not joined',
        'expired' => 'Code expired',
        'nudge' => 'Invited by text, not joined',
        'add' => 'No parent on record',
    ];

    /** Rows a checkbox can pick for codes in bulk. */
    public const SELECTABLE = ['ready', 'nudge', 'nocell', 'short', 'code', 'expired'];

    public function index(Request $request, ParentAppRoster $roster)
    {
        $rows = $this->ordered($roster->rows());
        $dupes = ParentAppRoster::duplicates($rows);
        $task = (string) $request->query('task', '');
        $task = $task === 'cell' ? 'nocell' : $task; // the 24 Nov card's links

        return view('parent-app.index', [
            'groups' => $rows->groupBy(fn ($r) => self::room($r)),
            'lite' => $rows->mapWithKeys(fn ($r) => [$r['child']['lan'] => self::lite($r)]),
            'counts' => ParentAppRoster::counts($rows),
            'dupes' => $dupes,
            'dupeOf' => self::dupeIndex($dupes),
            'tasks' => self::TASKS,
            'task' => array_key_exists($task, self::TASKS) ? $task : 'all',
            'roomPick' => mb_substr((string) $request->query('room', 'all'), 0, 40),
            'search' => mb_substr(trim((string) $request->query('q', '')), 0, 60),
            'waiting' => self::waiting($rows),
            'testOnApp' => $rows->where('state', ParentAppRoster::USING)->filter(fn ($r) => self::isTest($r['name']))->count(),
        ]);
    }

    /**
     * A printable sheet for the front desk: how a family gets on the app,
     * with a code to scan for the iPhone app and one for Android (25 Nov
     * 2026). A store link not set yet has no code, only a note on screen.
     */
    public function flyer(Request $request)
    {
        $appStore = config('daycare.parent_app.app_store_url');
        $playStore = config('daycare.parent_app.play_store_url');

        // "Include codes on flyer" (25 Nov 2026): the codes sheet after it —
        // the ones picked, or with codes=all every code still working.
        $codes = (string) $request->query('codes', '');
        $slips = $codes === '' ? [] : InvitationController::slips(
            $codes === 'all' ? ParentInvite::codes()->active()->pluck('id')->all() : InvitationController::ids($codes)
        );

        return view('parent-app.flyer', [
            'slips' => $slips,
            'printedOn' => now(config('app.timezone'))->format('D, M j'),
            'centre' => config('daycare.company.name'),
            'app' => config('daycare.parent_app.name'),
            'office' => config('daycare.messages.office_line'),
            'stores' => [
                ['iPhone', 'App Store', 'PARENT_APP_STORE_URL', $appStore, self::qr($appStore)],
                ['Android', 'Google Play', 'PARENT_APP_PLAY_URL', $playStore, self::qr($playStore)],
            ],
        ]);
    }

    /** A link as a QR code (an SVG data URI), or null when it isn't set. */
    public static function qr(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        $code = new \Endroid\QrCode\QrCode(
            data: $url,
            encoding: new \Endroid\QrCode\Encoding\Encoding('UTF-8'),
            // Printed and taped to a wall or a counter: a scuff still reads.
            errorCorrectionLevel: \Endroid\QrCode\ErrorCorrectionLevel::High,
            size: 240,
            margin: 8,
        );

        return (new \Endroid\QrCode\Writer\SvgWriter)->write($code)->getDataUri();
    }

    /** Invite this child's App parent, or resend their invite for this child. */
    public function invite(Request $request, Child $child, ParentOnboarding $onboarding)
    {
        $row = ParentAppRoster::rowFor(app(ParentAppRoster::class)->rows(), $child->id);
        // A record folded into another child's row: invite for the one shown.
        $child = $row ? Child::find($row['child']['id']) : $child;

        if (! $row || ! in_array($row['state'], [ParentAppRoster::NEVER, ParentAppRoster::INVITED], true)) {
            return $this->refuse($request, $row && $row['state'] === ParentAppRoster::USING
                ? $row['name'].' already uses the app.'
                : 'Nobody can use the app for '.$child->first_name.' yet — fix that first.');
        }

        $person = $row['contact'];
        $resend = ParentInvite::where('child_id', $child->id)->where('person_id', $person->id)->exists();

        try {
            $onboarding->sendInvite($child, $person, $request->user(), resend: $resend);
        } catch (\DomainException $e) {
            return $this->refuse($request, $e->getMessage());
        }

        $said = ($resend ? 'Invite resent to ' : 'Invite sent to ').$person->name.' for '.$child->first_name.'.';

        return $request->wantsJson()
            ? $this->rowAnswer($child, $said, $resend ? 'reminded' : 'sent')
            : back()->with('success', $said);
    }

    /** Invite every App parent who can use the app and has never been invited — once each. */
    public function inviteAll(Request $request, ParentAppRoster $roster, ParentOnboarding $onboarding)
    {
        $sent = 0;
        foreach ($roster->rows()->where('state', ParentAppRoster::NEVER)->unique('person_id') as $row) {
            $onboarding->sendInvite(Child::find($row['child']['id']), $row['contact'], $request->user(), resend: false);
            $sent++;
        }

        return back()->with('success', $sent === 0 ? 'Nobody is waiting for an invite.' : 'Invites sent to '.$sent.' '.($sent === 1 ? 'parent' : 'parents').'.');
    }

    /**
     * "Make app parent" — on a child's Family, or a row of this page (which
     * sends back=1 to come back here).
     */
    public function appParent(Request $request, Child $child, Person $person)
    {
        $here = $request->boolean('back')
            ? redirect()->to(url()->previous() ?: route('parent-app.index'))
            : redirect(route('children.show', $child).'#family');

        // The same child kept as more than one record (Jace Miller, 25 Nov
        // 2026): the page shows one row, so the pick goes on every record.
        $others = array_diff(ParentAppRoster::rowFor(app(ParentAppRoster::class)->rows(), $child->id)['child']['records'] ?? [], [$child->id]);

        try {
            AppParent::set($child, $person, $request->user());
            foreach (Child::whereIn('id', $others)->get() as $record) {
                try {
                    AppParent::set($record, $person, $request->user());
                } catch (\DomainException) {
                    // Not on that record, or restricted there: leave it as it is.
                }
            }
        } catch (\DomainException $e) {
            return $request->wantsJson()
                ? response()->json(['message' => $e->getMessage()], 422)
                : $here->with('error', $e->getMessage());
        }

        return $request->wantsJson()
            ? $this->rowAnswer($child, $person->name.' will get the app for '.$child->first_name.'.')
            : $here->with('success', $person->name.' is now the app parent for '.$child->first_name.'.');
    }

    /** "Turn on Gets texts": tick Texts on this person's current, unrestricted links. */
    public function texts(Request $request, Person $person)
    {
        $links = ParentAppRoster::textsOffLinks($person);

        foreach ($links as $link) {
            $link->forceFill(['gets_texts' => true])->save();
        }

        if ($links->isNotEmpty()) {
            AuditTrail::record('texts_on', 'Turned on Gets texts for '.$person->name.' (Parent app page)', $person, $person->name,
                ['person_id' => $person->id, 'child_ids' => $links->pluck('child_id')->all()]);
        }
        ParentAppRoster::forgetBadge();

        return back()->with('success', $links->isEmpty()
            ? 'Nothing to turn on for '.$person->name.'.'
            : 'Gets texts is on for '.$person->name.'.');
    }

    /** A refusal: JSON for the Family app page's buttons, a flash otherwise. */
    private function refuse(Request $request, string $message)
    {
        return $request->wantsJson()
            ? response()->json(['message' => $message], 422)
            : back()->with('error', $message);
    }

    /**
     * After a button on the Family app page: the child's row drawn again, and
     * the numbers it changes, so the page moves on without a reload.
     */
    public function rowAnswer(Child $child, string $message, ?string $just = null, array $extra = [])
    {
        ParentAppRoster::forgetBadge();
        $rows = app(ParentAppRoster::class)->rows();
        $row = ParentAppRoster::rowFor($rows, $child->id);
        $counts = ParentAppRoster::counts($rows);

        return response()->json([
            'message' => $message,
            'lan' => $row['child']['lan'] ?? $child->lan,
            'row' => $row ? self::lite($row) : null,
            'html' => $row ? view('parent-app._row', [
                'row' => $row,
                'just' => $just,
                'dupeOf' => self::dupeIndex(ParentAppRoster::duplicates($rows)),
            ])->render() : '',
            'waiting' => self::waiting($rows),
            'needsFix' => $counts['fixable'],
        ] + $extra);
    }

    /** What the page's filters need of a row. */
    public static function lite(array $row): array
    {
        return [
            'id' => $row['child']['id'],
            'task' => $row['task'],
            'room' => self::room($row),
            'search' => $row['search'],
            // The live code, for "Print codes for selected" and the flyer.
            'codeId' => ($row['code']['status'] ?? null) === 'active' ? $row['code']['id'] : null,
            'pick' => in_array($row['task'], self::SELECTABLE, true),
            'test' => self::isTest($row['name']),
        ];
    }

    private static function room(array $row): string
    {
        return $row['child']['room'] ?: 'No room';
    }

    /** Rooms in the centre's order, then what needs doing first, then by name. */
    public function ordered(Collection $rows): Collection
    {
        $order = array_flip(self::ROOMS);
        $rank = fn ($r) => $r['child']['room'] ? ($order[$r['child']['room']] ?? 50) : 99;
        $tasks = ['add' => 0, 'choose' => 1, 'nocell' => 2, 'short' => 3, 'expired' => 4, 'ready' => 5, 'code' => 6, 'nudge' => 7, 'other' => 8, 'on' => 9];

        return $rows->sortBy([
            fn ($a, $b) => $rank($a) <=> $rank($b),
            fn ($a, $b) => (string) $a['child']['room'] <=> (string) $b['child']['room'],
            fn ($a, $b) => ($tasks[$a['task']] ?? 9) <=> ($tasks[$b['task']] ?? 9),
            fn ($a, $b) => $a['child']['name'] <=> $b['child']['name'],
        ])->values();
    }

    /** lan of the row shown => how many records it stands for, for the "3 records" tag. */
    public static function dupeIndex(Collection $dupes): array
    {
        // A loop, not mapWithKeys/flatMap: LANs are numeric keys, which a merge renumbers.
        $of = [];
        foreach ($dupes as $d) {
            $of[$d['lan']] = $d['count'];
        }

        return $of;
    }

    /** Grown-ups "Invite all ready families" would text — once each. */
    private static function waiting(Collection $rows): int
    {
        return $rows->where('state', ParentAppRoster::NEVER)->pluck('person_id')->unique()->count();
    }

    /** The test account the office signs in with — named "Test …". */
    public static function isTest(?string $name): bool
    {
        return (bool) preg_match('/^test\b/i', trim((string) $name));
    }
}
