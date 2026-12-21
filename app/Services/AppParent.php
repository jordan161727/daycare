<?php

namespace App\Services;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who uses the AngelNest app for a child: one parent, the "App parent"
 * (24 Nov 2026).
 *
 * Eligible: Texts ticked and no restriction — the sign-in code comes by
 * text, and a restricted person never gets in. Then, for each child:
 *
 *   PICKED  the eligible link marked is_app_parent;
 *   ONLY    none marked, and exactly one eligible link — that one, with
 *           nothing written (so a child with one ticked parent needs no pick);
 *   PICK    none marked and two or more eligible — nobody until the office
 *           chooses on the child's Family;
 *   NONE    nobody eligible.
 *
 * A marked link that stops being eligible (Texts unticked, a restriction
 * added) no longer counts; the rule falls through to ONLY / PICK.
 */
class AppParent
{
    public const PICKED = 'picked';

    public const ONLY = 'only';

    public const PICK = 'pick';

    public const NONE = 'none';

    /**
     * Could be the App parent without a pick: Texts ticked, no restriction,
     * and a US mobile the sign-in can match (QA, 24 Nov 2026: Aariz read "3
     * parents have Texts" while two of the three had no usable cell).
     */
    public static function eligible(ChildPerson $link): bool
    {
        return self::allowed($link) && Person::e164($link->person?->cell) !== null;
    }

    /** May be the App parent at all: Texts ticked and no restriction. */
    public static function allowed(ChildPerson $link): bool
    {
        return (bool) $link->gets_texts && blank($link->restriction);
    }

    /**
     * @param  Collection<int, ChildPerson>  $links  every link of ONE child
     * @return array{state: string, link: ?ChildPerson, eligible: int, candidates: Collection}
     */
    public static function of(Collection $links): array
    {
        $links->loadMissing('person');
        $eligible = $links->filter(fn (ChildPerson $l) => self::eligible($l))->values();
        // A pick stands while it is allowed, even with a number to put right —
        // that is a fix for the App parent, not a reason to choose again.
        $picked = $links->first(fn (ChildPerson $l) => $l->is_app_parent && self::allowed($l));

        if ($picked !== null) {
            return ['state' => self::PICKED, 'link' => $picked, 'eligible' => $eligible->count(), 'candidates' => $eligible];
        }

        return match (true) {
            $eligible->count() === 1 => ['state' => self::ONLY, 'link' => $eligible->first(), 'eligible' => 1, 'candidates' => $eligible],
            $eligible->count() > 1 => ['state' => self::PICK, 'link' => null, 'eligible' => $eligible->count(), 'candidates' => $eligible],
            default => ['state' => self::NONE, 'link' => null, 'eligible' => 0, 'candidates' => $eligible],
        };
    }

    /**
     * Signed in as the only possible App parent: the choice is written down,
     * so a second parent's number put right later does not lock them out.
     */
    public static function pin(ChildPerson $link): void
    {
        if (! $link->is_app_parent) {
            $link->forceFill(['is_app_parent' => true])->save();
        }
    }

    /** The child's links, for of(). */
    public static function linksOf(int $childId): Collection
    {
        return ChildPerson::where('child_id', $childId)->with('person')->get();
    }

    /** Whether this person is the child's App parent. */
    public static function is(int $childId, int $personId, ?Collection $links = null): bool
    {
        return self::of($links ?? self::linksOf($childId))['link']?->person_id === $personId;
    }

    /**
     * Make this person the child's App parent: the mark moves off anyone
     * else, and their Texts is ticked (the sign-in code comes by text).
     *
     * @throws \DomainException for a restricted link
     */
    public static function set(Child $child, Person $person, ?User $by): void
    {
        $link = ChildPerson::where('child_id', $child->id)->where('person_id', $person->id)->firstOrFail();

        if (filled($link->restriction)) {
            throw new \DomainException($person->name.' is a restricted contact and can’t be the app parent.');
        }

        $before = self::of(self::linksOf($child->id))['link']?->person?->name;

        DB::transaction(function () use ($child, $link) {
            ChildPerson::where('child_id', $child->id)->where('id', '!=', $link->id)->update(['is_app_parent' => false]);
            $link->forceFill(['is_app_parent' => true, 'gets_texts' => true])->save();
        });
        ParentAppRoster::forgetBadge();

        AuditTrail::record(
            'app_parent',
            $person->name.' is now the app parent for '.$child->first_name.' '.$child->last_name.($before && $before !== $person->name ? ' (was '.$before.')' : ''),
            $child,
            $child->first_name.' '.$child->last_name,
            ['child_id' => $child->id, 'person_id' => $person->id],
            $by,
        );
    }
}
