<?php

namespace App\Services;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\ParentInvite;
use App\Models\Person;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The Parent app page (24 Nov 2026): one row a CHILD — one parent a child
 * uses the app — saying who that App parent is, where they are with
 * AngelNest, and when nobody can, the one thing to fix.
 *
 * QA, 24 Nov 2026: a row a parent showed Aariz three times, once for each
 * adult on his record. The office thinks in children: who uses the app for
 * Aariz? So the row is the child, the contact is the App parent
 * (App\Services\AppParent), and a child still to be decided lists the
 * parents who could be, each with a button that makes them it.
 *
 * Listed: every Active and Pending child, and a withdrawn child whose App
 * parent had been invited or was on the app — so the office sees they lost
 * access.
 */
class ParentAppRoster
{
    public const USING = 'using';

    public const INVITED = 'invited';

    public const NEVER = 'never';

    public const CANT = 'cant';

    /** Cache key for the sidebar's "needs a fix" badge. */
    public const BADGE_KEY = 'parent-app.needs-fix';

    /** Reasons the office can put right from here. */
    public const FIXABLE = ['cell', 'pick', 'make', 'add'];

    /** Row tasks that count as "Need a fix" — the card and the sidebar badge. */
    public const FIX_TASKS = ['choose', 'nocell', 'short', 'add'];

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(): Collection
    {
        $children = Child::query()
            ->whereIn('status', ['Active', 'Pending', 'Inactive'])
            ->with(['personLinks.person'])
            ->orderBy('last_name')->orderBy('first_name')
            ->get();

        $personIds = $children->flatMap(fn (Child $c) => $c->personLinks->pluck('person_id'))->unique()->values()->all();

        // Every texted link and invite code these people were given, newest first.
        $allInvites = ParentInvite::whereIn('person_id', $personIds)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get(['id', 'child_id', 'person_id', 'kind', 'created_at', 'expires_at', 'used_at', 'cancelled_at', 'attempts'])
            ->groupBy('person_id');
        $invites = ParentInvite::whereIn('person_id', $personIds)->texts()
            ->select('child_id', 'person_id', DB::raw('max(created_at) as at'))
            ->groupBy('child_id', 'person_id')->get()
            ->mapWithKeys(fn ($r) => [$r->child_id.'|'.$r->person_id => $r->at]);
        $resendsToday = ParentInvite::whereIn('person_id', $personIds)->texts()
            ->where('resend_count', '>', 0)
            ->where('created_at', '>=', now(config('app.timezone'))->startOfDay()->utc())
            ->select('child_id', 'person_id', DB::raw('count(*) as n'))
            ->groupBy('child_id', 'person_id')->get()
            ->mapWithKeys(fn ($r) => [$r->child_id.'|'.$r->person_id => (int) $r->n]);
        $lastToken = DB::table('personal_access_tokens')
            ->where('tokenable_type', Person::class)
            ->whereIn('tokenable_id', $personIds)
            ->select('tokenable_id', DB::raw('max(coalesce(last_used_at, created_at)) as at'))
            ->groupBy('tokenable_id')->pluck('at', 'tokenable_id');

        return $children->map(function (Child $child) use ($invites, $resendsToday, $lastToken) {
            $links = $child->personLinks->filter(fn (ChildPerson $l) => $l->person !== null)->values();
            $app = AppParent::of($links);
            $withdrawn = ! in_array($child->status, ['Active', 'Pending'], true);

            // A withdrawn child is listed only while their App parent had been
            // invited or was on the app.
            $appPerson = $app['link']?->person;
            if ($withdrawn && (! $appPerson || $appPerson->app_status === Person::APP_NOT_INVITED)) {
                return null;
            }

            [$state, $problem, $contact, $candidates] = $this->assess($child, $links, $app, $withdrawn);

            $key = $contact ? $child->id.'|'.$contact->id : null;
            $invitedAt = $key && isset($invites[$key]) ? Carbon::parse($invites[$key]) : null;
            $signedInAt = $contact
                ? collect([$lastToken[$contact->id] ?? null, $contact->app_activated_at])->filter()->map(fn ($t) => Carbon::parse($t))->max()
                : null;
            $contactLink = $contact ? $links->firstWhere('person_id', $contact->id) : null;

            // Signed in to the app before its status was kept (QA, 24 Nov 2026:
            // a parent who signed in on Nov 20 read "Never invited"): on the app.
            if ($signedInAt !== null && in_array($state, [self::NEVER, self::INVITED], true)) {
                $state = self::USING;
            }

            return [
                'child' => [
                    'id' => $child->id,
                    'lan' => $child->lan,
                    'name' => $child->first_name.' '.$child->last_name,
                    'first' => $child->first_name,
                    'dob' => $child->dob?->format('Y-m-d'),
                    'records' => [$child->id],
                    'initials' => mb_strtoupper(mb_substr((string) $child->first_name, 0, 1).mb_substr((string) $child->last_name, 0, 1)),
                    'room' => $child->classroom,
                    'withdrawn' => $withdrawn,
                ],
                'task' => self::task($state, $problem),
                'contact' => $contact,
                'person_id' => $contact?->id,
                'name' => $contact?->name,
                'cellEnd' => $contact && Person::e164($contact->cell) ? substr(Person::e164($contact->cell), -4) : null,
                'cell' => $contact ? (trim((string) $contact->cell) ?: null) : null,
                'cellOk' => $contact && Person::e164($contact->cell) !== null,
                'joinedAt' => $contact?->app_activated_at ?? ($state === self::USING ? $signedInAt : null),
                'relationship' => $contactLink?->relationship ?: ($contact ? 'Contact' : '—'),
                // Set by a pick, or the only one who could be (written on sign-in).
                'picked' => $app['state'] === AppParent::PICKED,
                'candidates' => $candidates,
                'state' => $state,
                'problem' => $problem,
                'invitedAt' => $invitedAt,
                'signedInAt' => $signedInAt,
                'resendsLeft' => max(0, ParentInvite::RESENDS_PER_DAY - (int) ($key ? ($resendsToday[$key] ?? 0) : 0)),
                'search' => mb_strtolower($child->first_name.' '.$child->last_name.' '.$links->map(fn ($l) => $l->person->name)->implode(' ')),
            ];
        })->filter()
            ->pipe(fn ($rows) => self::collapse($rows))
            ->map(fn ($row) => self::withCodes($row, $allInvites[$row['person_id']] ?? collect()))
            ->sortBy(fn ($r) => [['cant' => 0, 'never' => 1, 'invited' => 2, 'using' => 3][$r['state']], $r['child']['name']])
            ->values();
    }

    /**
     * Where one child stands.
     *
     * @return array{0: string, 1: ?array, 2: ?Person, 3: list<array{person_id: int, name: string, rel: string}>}
     *   problem: {text, fix} — fix: cell (put the App parent's number right),
     *   pick (choose among those who could), make (nobody has Texts: make a
     *   guardian the App parent, which ticks it), add (nobody on file),
     *   review (restricted — the director decides), none (withdrawn)
     */
    private function assess(Child $child, Collection $links, array $app, bool $withdrawn): array
    {
        $choice = fn (Collection $ls) => $ls->map(fn (ChildPerson $l) => [
            'person_id' => $l->person_id,
            'name' => $l->person->name,
            'rel' => $l->relationship ?: 'Contact',
        ])->values()->all();

        if ($withdrawn) {
            return [self::CANT, ['text' => 'Child is withdrawn', 'fix' => 'none'], $app['link']?->person, []];
        }

        if ($app['link'] !== null) {
            $person = $app['link']->person;

            // On the app — joined with an invite code, say — whatever their number.
            if ($person->app_status === Person::APP_ACTIVE || $person->app_activated_at !== null) {
                return [self::USING, null, $person, []];
            }

            if (Person::e164($person->cell) === null) {
                return [self::CANT, self::cellProblem($person), $person, []];
            }

            $state = match (true) {
                $person->app_status === Person::APP_ACTIVE || $person->app_activated_at !== null => self::USING,
                $person->app_status === Person::APP_INVITED => self::INVITED,
                default => self::NEVER,
            };

            return [$state, null, $person, []];
        }

        if ($app['state'] === AppParent::PICK) {
            return [self::CANT, ['text' => 'Pick the app parent — '.$app['eligible'].' could use it', 'fix' => 'pick'], null, $choice($app['candidates'])];
        }

        // Nobody with Texts and a usable number: a guardian who could be.
        $open = $links->filter(fn (ChildPerson $l) => blank($l->restriction) && ($l->is_guardian || $l->gets_texts));
        $withCell = $open->filter(fn (ChildPerson $l) => Person::e164($l->person->cell) !== null);

        if ($withCell->isNotEmpty()) {
            return [self::CANT, ['text' => 'Nobody has Gets texts — make a parent the app parent', 'fix' => 'make'], null, $choice($withCell)];
        }
        if ($open->isNotEmpty()) {
            $first = $open->sortBy(fn ($l) => [$l->gets_texts ? 0 : 1, $l->priority ?? 99])->first()->person;

            return [self::CANT, self::cellProblem($first), $first, []];
        }
        if ($links->contains(fn (ChildPerson $l) => filled($l->restriction))) {
            return [self::CANT, ['text' => 'Restricted contact', 'fix' => 'review'], null, []];
        }

        return [self::CANT, ['text' => 'No parent on file', 'fix' => 'add'], null, []];
    }

    private static function cellProblem(Person $person): array
    {
        $digits = Person::digits($person->cell);

        return match (true) {
            $digits === '' => ['text' => 'No cell number on file', 'fix' => 'cell', 'why' => 'none'],
            strlen($digits) === 7 => ['text' => 'Cell has only 7 digits — needs the area code', 'fix' => 'cell', 'why' => 'short'],
            default => ['text' => 'Cell isn’t a US mobile number the app can text', 'fix' => 'cell', 'why' => 'bad'],
        };
    }

    /**
     * The Family app page's "What needs doing" card a row belongs to (25 Nov
     * 2026): choose (pick / make), cell, add, nudge (invited), ready (never
     * invited), on (on the app), other (restricted or withdrawn).
     */
    public static function task(string $state, ?array $problem): string
    {
        return match (true) {
            $state === self::USING => 'on',
            $state === self::INVITED => 'nudge',
            $state === self::NEVER => 'ready',
            in_array($problem['fix'] ?? '', ['pick', 'make'], true) => 'choose',
            ($problem['fix'] ?? '') === 'cell' => 'cell',
            ($problem['fix'] ?? '') === 'add' => 'add',
            default => 'other',
        };
    }

    /**
     * Invite codes (25 Nov 2026): the newest code for this child's app
     * grown-up (on any record the child is kept as), and the task it moves
     * the row to. A row with a live code isn't waiting on a cell number any
     * more — the code needs none.
     *
     *   code     a code is out and still works — "Code ready"
     *   expired  the newest invite is a code that ran out or locked
     *   nocell / short  a cell problem and no live code ("short" also takes
     *            a number that isn't a US cell)
     *   nudge    invited by text, not joined
     */
    private static function withCodes(array $row, Collection $invites): array
    {
        $mine = $invites->filter(fn (ParentInvite $i) => in_array($i->child_id, $row['child']['records'], true))->values();
        $latest = $mine->first();
        $code = $mine->first(fn (ParentInvite $i) => $i->isCode());
        $text = $mine->first(fn (ParentInvite $i) => ! $i->isCode());

        $row['via'] = $latest?->kind;
        $row['code'] = $code ? ['id' => $code->id, 'status' => $code->status, 'expires' => $code->expires_at, 'at' => $code->created_at] : null;

        $task = $row['task'];
        if (! in_array($task, ['on', 'choose', 'add', 'other'], true)) {
            $task = match (true) {
                $code?->status === 'active' => 'code',
                $latest?->isCode() && in_array($code->status, ['expired', 'locked'], true) => 'expired',
                $task === 'cell' => ($row['problem']['why'] ?? '') === 'none' ? 'nocell' : 'short',
                // "Invited" only by a code that was stopped: not invited now.
                $task === 'nudge' && $text === null && $code !== null => 'ready',
                default => $task,
            };
        }
        $row['task'] = $task;

        return $row;
    }

    /**
     * One row for one child (QA, 25 Nov 2026: Jace Miller twice in Infant,
     * three times in School Age — the same boy entered more than once). Records
     * with the same name, the same birthday and the same room are one child
     * here: the row furthest along with the app is kept, and 'records' lists
     * every record's id so a pick or an invite reaches them all. Withdrawn
     * children and records with no birthday are never folded together.
     */
    private static function collapse(Collection $rows): Collection
    {
        $rank = [self::USING => 0, self::INVITED => 1, self::NEVER => 2, self::CANT => 3];

        return $rows->groupBy(fn ($r) => $r['child']['withdrawn'] || ! $r['child']['dob']
                ? 'id:'.$r['child']['id']
                : mb_strtolower(trim($r['child']['name'])).'|'.$r['child']['dob'].'|'.mb_strtolower((string) $r['child']['room']))
            ->map(function (Collection $g) use ($rank) {
                $keep = $g->sortBy([
                    fn ($a, $b) => $rank[$a['state']] <=> $rank[$b['state']],
                    fn ($a, $b) => $a['child']['id'] <=> $b['child']['id'],
                ])->first();
                $keep['child']['records'] = $g->pluck('child.id')->sort()->values()->all();
                $keep['child']['lans'] = $g->sortBy('child.id')->pluck('child.lan')->values()->all();

                return $keep;
            })->values();
    }

    /**
     * Children kept as more than one record — shown once on the page, but
     * still to be merged, or the app grown-up sees the child once a record.
     *
     * @return Collection<int, array{name: string, room: ?string, count: int, lans: list<string>, who: list<string>}>
     */
    public static function duplicates(Collection $rows): Collection
    {
        return $rows->filter(fn ($r) => count($r['child']['records'] ?? []) > 1)
            ->map(fn ($r) => [
                'name' => $r['child']['name'],
                'room' => $r['child']['room'],
                'count' => count($r['child']['records']),
                'lan' => $r['child']['lan'],
                'lans' => $r['child']['lans'],
                'who' => collect($r['contact'] ? [$r['name']] : array_column($r['candidates'], 'name'))
                    ->map(fn ($n) => Str::before($n, ' '))->unique()->values()->all(),
            ])->sortByDesc('count')->values();
    }

    /** The row a child's record is shown on — its own, or the one it was folded into. */
    public static function rowFor(Collection $rows, int $childId): ?array
    {
        return $rows->first(fn ($r) => in_array($childId, $r['child']['records'] ?? [$r['child']['id']], true));
    }

    /** @return array{using: int, invited: int, never: int, cant: int, fixable: int, blocked: int, all: int} */
    public static function counts(Collection $rows): array
    {
        $by = $rows->countBy('state');
        $cant = $rows->where('state', self::CANT);
        // A fix the office can make before anyone can join: a choice, a cell
        // problem with no live code (a code needs no number), nobody on file.
        $fixable = $rows->whereIn('task', self::FIX_TASKS)->count();

        return [
            'using' => $by[self::USING] ?? 0,
            'invited' => $by[self::INVITED] ?? 0,
            'never' => $by[self::NEVER] ?? 0,
            'cant' => $cant->count(),
            'fixable' => $fixable,
            'blocked' => $rows->where('task', 'other')->count(),
            'all' => $rows->count(),
        ];
    }

    /** The sidebar badge: children whose app use needs something the office can do. */
    public function needsFix(): int
    {
        return (int) Cache::remember(self::BADGE_KEY, 300, fn () => self::counts($this->rows())['fixable']);
    }

    public static function forgetBadge(): void
    {
        Cache::forget(self::BADGE_KEY);
    }

    /** The links of this person a "Turn on Gets texts" press may tick: current, unrestricted, unticked. */
    public static function textsOffLinks(Person $person): Collection
    {
        return ChildPerson::where('person_id', $person->id)
            ->where('gets_texts', false)
            ->with('child:id,status')
            ->get()
            ->filter(fn (ChildPerson $l) => blank($l->restriction)
                && in_array($l->child?->status, ['Active', 'Pending'], true));
    }
}
