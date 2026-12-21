<?php

namespace App\Http\Controllers;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use App\Services\PeopleDirectory;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The People step and the person drawer, from the server's side.
 *
 * Everything here answers JSON: the step is one screen that links, unlinks and
 * edits without leaving the child, and a page reload between each of those
 * would lose whatever else the form has open.
 *
 * Who may do any of it is the same rule as the child's record itself — a
 * teacher keeps the record of the children in their own rooms, and that
 * includes who may collect them. Checked per call against the child, not
 * assumed from the route.
 */
class PersonController extends Controller
{
    /** The relationships the dropdowns offer, in the order they are listed. */
    public const RELATIONSHIPS = [
        'Mother', 'Father', 'Stepparent', 'Grandmother', 'Grandfather',
        'Aunt/Uncle', 'Nanny', 'Family friend', 'Other',
    ];

    public function __construct(private PeopleDirectory $directory) {}

    /** Adults matching a name or a number, for the search box on the step. */
    public function search(Request $request)
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120']]);

        $child = $this->childFor($request);

        $people = $this->directory->search($data['q'] ?? '', reader: $request->user());

        return response()->json([
            'people' => $people->map(fn (Person $person) => $this->asSearchResult($person, $child))->values(),
        ]);
    }

    /**
     * One child's list, as the server has it.
     *
     * Read back after a write that can renumber the call order: ticking a
     * second emergency contact moves the third, and a list that only updated
     * the row somebody touched would show two number twos.
     */
    public function forChild(Request $request, Child $child)
    {
        abort_unless(Child::whereKey($child->getKey())->visibleTo($request->user())->exists(), 403);

        return response()->json([
            'people' => $this->directory->forChild($child)
                ->map(fn (ChildPerson $link) => [
                    'id' => $link->person_id,
                    'name' => $link->person?->name,
                    'cell' => Person::displayPhone($link->person?->cell),
                    'relationship' => $link->relationship,
                    'is_guardian' => $link->is_guardian,
                    'can_pickup' => $link->can_pickup,
                    'is_emergency' => $link->is_emergency,
                    'priority' => $link->priority,
                    'restriction' => $link->restriction,
                    'linked_count' => $link->person?->links_count ?? 1,
                ])->values(),
        ]);
    }

    /** Create a person and link them to the child in one press. */
    public function store(Request $request)
    {
        $child = $this->childFor($request, required: true);

        $data = $request->validate($this->personRules() + $this->linkRules() + ['create_anyway' => ['nullable', 'boolean']]);
        $data['cell'] = Person::e164($data['cell']);

        /*
         * "Create a new person" creates a new person (QA, 15 Dec 2026).
         *
         * It used to link whoever already had the number typed, silently,
         * with the Pick-up and Emergency ticks meant for the new person: "QA
         * Parent" on (716) 555-0199 put Maria Hibbert on another family's
         * child as cleared to collect. Now a match stops the save and says
         * who it is; linking them is a separate, explicit press (people.link,
         * which ticks nothing). A mobile already on file is never given to a
         * second person — replies to texts are matched by number. A name
         * already on file with a different mobile may be a different person:
         * "Create anyway" (create_anyway) goes ahead.
         */
        $byCell = filled($data['cell']) ? $this->sameCell($data['cell']) : null;
        $byName = $byCell ? null : $this->sameName($data['name'] ?? null);
        $match = $byCell ?? (($data['create_anyway'] ?? false) ? null : $byName);

        if ($match) {
            $already = $match->links()->where('child_id', $child->id)->exists();
            $first = strtok(trim($match->name), ' ') ?: $match->name;

            return response()->json([
                'status' => 'match',
                'reason' => $byCell ? 'cell' : 'name',
                'message' => $byCell
                    ? $match->name.' already uses this number'.($already ? ' and is already on this record.' : ' — link them instead?')
                    : 'Someone called '.$match->name.' is already on file'.($already ? ' on this record.' : ' with a different number — the same person? Link them instead, or create a new person.'),
                'match' => [
                    'id' => $match->id,
                    'name' => $match->name,
                    'first' => $first,
                    'cell' => Person::displayPhone($match->cell),
                    'children' => $match->links()->with('child:id,first_name,last_name')->get()
                        ->map(fn (ChildPerson $link) => trim(($link->child->first_name ?? '').' '.($link->child->last_name ?? '')))->filter()->values(),
                    'already_linked' => $already,
                ],
                'can_create_anyway' => ! $byCell,
            ], 409);
        }

        unset($data['create_anyway']);
        $person = $this->directory->createNew($data);
        $link = $this->directory->link($child, $person, $data);

        return response()->json([
            'status' => 'created',
            'person' => $this->asRow($link->fresh('person'), $child),
        ]);
    }

    /** Somebody already on file with this mobile, compared digit for digit. */
    private function sameCell(string $cell): ?Person
    {
        $digits = Person::digits($cell);

        return $digits === '' ? null : Person::whereNotNull('cell')->get()->first(fn (Person $p) => Person::digits($p->cell) === $digits);
    }

    /** Somebody already on file under the same name, however it was spaced or cased. */
    private function sameName(?string $name): ?Person
    {
        $wanted = Person::normalizeName($name);

        return $wanted === '' ? null : Person::all()->first(fn (Person $p) => Person::normalizeName($p->name) === $wanted);
    }

    /** Change a person's own fields — for every child they are linked to. */
    public function update(Request $request, Person $person)
    {
        $this->authoriseForAnyLinkedChild($request, $person);

        $data = $request->validate($this->personRules());
        $data['cell'] = Person::e164($data['cell']);

        $this->directory->update($person, $data);

        return response()->json(['status' => 'ok', 'person' => $this->asPerson($person->fresh(), withSsn: true)]);
    }

    /** The drawer: the person, and every child they belong to. */
    public function show(Request $request, Person $person)
    {
        $this->authoriseForAnyLinkedChild($request, $person);

        $links = $person->links()->with('child:id,first_name,last_name,lan,classroom,address,city,zip')->get();

        $shown = $this->asPerson($person, withSsn: true);
        if ($shown['ssn_last4'] !== null) {
            \App\Services\SensitiveAccess::record(\App\Services\SensitiveAccess::VIEWED, 'last four shown for '.$person->name, $person, $person->name);
        }

        return response()->json([
            'person' => $shown,
            'children' => $links->map(fn (ChildPerson $link) => [
                'id' => $link->child_id,
                'name' => trim(($link->child->first_name ?? '').' '.($link->child->last_name ?? '')),
                'lan' => $link->child->lan ?? null,
                'classroom' => $link->child->classroom ?? null,
                'relationship' => $link->relationship,
                'is_guardian' => $link->is_guardian,
                'can_pickup' => $link->can_pickup,
                'is_emergency' => $link->is_emergency,
                'priority' => $link->priority,
                'restriction' => $link->restriction,
            ])->values(),
            'relationships' => self::RELATIONSHIPS,
        ]);
    }

    /** Rule 6: only once nothing points at them. */
    public function destroy(Request $request, Person $person)
    {
        $this->authoriseForAnyLinkedChild($request, $person);

        if (! $this->directory->delete($person)) {
            return response()->json([
                'status' => 'linked',
                'message' => 'This person is still on a child\'s record. Unlink them first.',
            ], 422);
        }

        return response()->json(['status' => 'deleted']);
    }

    /** Set what an existing person is for this child. */
    public function link(Request $request, Person $person)
    {
        $child = $this->childFor($request, required: true);

        $data = $request->validate($this->linkRules());

        $link = $this->directory->link($child, $person, $data);

        return response()->json([
            'status' => 'ok',
            'person' => $this->asRow($link->fresh('person'), $child),
            'lacks_guardian' => $this->directory->lacksGuardian($child),
        ]);
    }

    /** Take them off this child, leaving the record and their other children. */
    public function unlink(Request $request, Person $person)
    {
        $child = $this->childFor($request, required: true);

        $this->directory->unlink($child, $person);

        return response()->json([
            'status' => 'ok',
            'lacks_guardian' => $this->directory->lacksGuardian($child),
        ]);
    }

    private function personRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'home_phone' => ['nullable', 'string', 'max:40'],
            'work_phone' => ['nullable', 'string', 'max:40'],
            // Required by hand, though the column is not: a person typed in on
            // this screen is somebody the centre will have to ring. A record
            // carried over from a paper form may legitimately have no number.
            // A US mobile, kept as +1 and ten digits (QA #28): "abc12" is not
            // somebody the centre can ring or text.
            'cell' => ['required', 'string', 'max:40', function (string $attribute, mixed $value, \Closure $fail) {
                if (Person::e164((string) $value) === null) {
                    $fail('Enter a 10-digit US mobile number, like (716) 555-0134.');
                }
            }],
            'alternate_phone' => ['nullable', 'string', 'max:40'],
            'fax' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:255'],
            'employer' => ['nullable', 'string', 'max:255'],
            'title' => ['nullable', 'string', 'max:120'],
            // Directors and the office only (QA #34): a teacher's form has no
            // SSN box, and a request that carries one anyway is refused.
            'ssn' => \App\Services\SensitiveAccess::allowed() ? ['nullable', 'string', 'max:40'] : ['prohibited'],
            'drivers_license' => ['nullable', 'string', 'max:60'],
        ];
    }

    private function linkRules(): array
    {
        return [
            'relationship' => ['nullable', Rule::in(self::RELATIONSHIPS)],
            'is_guardian' => ['nullable', 'boolean'],
            'can_pickup' => ['nullable', 'boolean'],
            'is_emergency' => ['nullable', 'boolean'],
            'pays_fees' => ['nullable', 'boolean'],
            'gets_texts' => ['nullable', 'boolean'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:99'],
            'restriction' => ['nullable', 'string', 'max:255'],
            // Pick-up on some days only: short weekday names, "Mon,Thu". Blank is every day.
            'pickup_days' => ['nullable', 'string', 'max:40', 'regex:/^\s*(Mon|Tue|Wed|Thu|Fri|Sat|Sun)(\s*,\s*(Mon|Tue|Wed|Thu|Fri|Sat|Sun))*\s*$/'],
        ];
    }

    /** The child this call is about, checked against who is asking. */
    private function childFor(Request $request, bool $required = false): ?Child
    {
        $id = $request->input('child_id');

        if (blank($id)) {
            abort_if($required, 422, 'No child given.');

            return null;
        }

        $child = Child::findOrFail($id);

        abort_unless(
            Child::whereKey($child->getKey())->visibleTo($request->user())->exists(),
            403
        );

        // Required means a write to the child's family (store, link, unlink):
        // an archived record is read-only until restored.
        abort_if($required && $child->isArchived(), 423, 'This record is archived and read-only until restored.');

        return $child;
    }

    /**
     * A person is readable by whoever may see any child they belong to.
     *
     * The drawer shows every linked child, which is the point of it — a teacher
     * opening Kaylynn sees that she is also the mother of a child in another
     * room. That is the record being one record; hiding half of it would put
     * them back to wondering whether it is the same woman.
     */
    private function authoriseForAnyLinkedChild(Request $request, Person $person): void
    {
        $user = $request->user();

        if ($user?->isAdmin()) {
            return;
        }

        $visible = $person->links()
            ->whereHas('child', fn ($query) => $query->visibleTo($user))
            ->exists();

        // A person nobody is linked to belongs to no room, so no teacher holds
        // them: editing or deleting a record like that is the office's (QA
        // probe D26). Creating one goes through store(), which links it in
        // the same press.
        abort_unless($visible, 403);
    }

    /**
     * One person for a screen. The SSN's last four only where it is shown —
     * the drawer, and the answer to saving it — and only to an admin; every
     * other answer carries null.
     */
    private function asPerson(Person $person, bool $withSsn = false): array
    {
        return [
            'id' => $person->id,
            'name' => $person->name,
            'address' => $person->address,
            'home_phone' => $person->home_phone,
            'work_phone' => $person->work_phone,
            'cell' => Person::displayPhone($person->cell),
            'alternate_phone' => $person->alternate_phone,
            'fax' => $person->fax,
            'email' => $person->email,
            'employer' => $person->employer,
            'title' => $person->title,
            // Never the whole number to a screen: the last four is what anybody
            // checking an identity actually reads off it.
            'ssn_last4' => $withSsn && \App\Services\SensitiveAccess::allowed() ? $person->ssnLast4() : null,
            'can_see_ssn' => \App\Services\SensitiveAccess::allowed(),
            'drivers_license' => $person->drivers_license,
            'linked_count' => $person->links()->count(),
        ];
    }

    /** One row of the Linked people table. */
    private function asRow(ChildPerson $link, Child $child): array
    {
        return $this->asPerson($link->person) + [
            'relationship' => $link->relationship,
            'is_guardian' => $link->is_guardian,
            'can_pickup' => $link->can_pickup,
            'is_emergency' => $link->is_emergency,
            'pays_fees' => $link->pays_fees,
            'gets_texts' => $link->gets_texts,
            'priority' => $link->priority,
            'restriction' => $link->restriction,
            // What the row shows as the address when the person has none of
            // their own — resolved here rather than copied onto the person.
            'address_shown' => $link->person->address ?: $child->address,
        ];
    }

    /** One row of the search results, which says whether they are already on. */
    private function asSearchResult(Person $person, ?Child $child): array
    {
        $families = $person->links
            ->map(fn (ChildPerson $link) => trim(($link->relationship ? $link->relationship.' of ' : '')
                .trim(($link->child->first_name ?? '').' '.($link->child->last_name ?? ''))))
            ->filter()
            ->values();

        return [
            'id' => $person->id,
            'name' => $person->name,
            'cell' => Person::displayPhone($person->cell),
            'families' => $families,
            'already_linked' => $child !== null && $person->links->contains('child_id', $child->id),
        ];
    }
}
