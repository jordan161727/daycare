<?php

namespace App\Console\Commands;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use App\Services\AppParent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A pretend child for testing the parent app (QA, Dec 2026), so the app test
 * account no longer has to look at a real family's child.
 *
 *   php artisan qa:familytest            plan only, writes nothing
 *   php artisan qa:familytest --apply    creates "QA Familytest" and links it
 *
 * The child is Pending, in the room "QA Test room" (a set room, not a real
 * one, so no roster or room count picks it up), and is linked only to
 * "Test Parent (app testing)" as that parent's app child. Running it again
 * changes nothing. It never touches the parent's other links: unlinking a
 * real child is the office's call, made on that child's Family tab.
 */
class MakeQaFamilytest extends Command
{
    public const CHILD = 'QA Familytest';

    public const PARENT = 'Test Parent (app testing)';

    public const ROOM = 'QA Test room';

    protected $signature = 'qa:familytest {--apply : Create the child and the link (without it, only the plan is printed)}';

    protected $description = 'Create the test child "QA Familytest", linked only to the app test parent';

    public function handle(): int
    {
        $parent = Person::where('name', self::PARENT)->first();
        if (! $parent) {
            $this->error('There is no "'.self::PARENT.'" to link the child to. Nothing was created.');

            return self::FAILURE;
        }

        $child = Child::where('child_name', self::CHILD)->first();
        $linked = $child && ChildPerson::where('child_id', $child->id)->where('person_id', $parent->id)->exists();

        $this->line(($this->option('apply') ? '' : 'PLAN ONLY — ').'Test child for the parent app · database '.DB::connection()->getDatabaseName());
        $this->line($child ? '  child   "'.self::CHILD.'" already exists (#'.$child->id.')' : '  child   create "'.self::CHILD.'", Pending, room "'.self::ROOM.'"');
        $this->line($linked ? '  link    already linked to "'.self::PARENT.'"' : '  link    link to "'.self::PARENT.'" as the app parent');

        $others = $parent->children()->where('children.child_name', '!=', self::CHILD)->get(['children.id', 'children.child_name', 'children.lan']);
        foreach ($others as $other) {
            $this->line('  note    "'.self::PARENT.'" is also linked to '.$other->child_name.' (LAN '.($other->lan ?: '—').'). Left as it is.');
        }

        if (! $this->option('apply')) {
            $this->line('Nothing written. Run again with --apply.');

            return self::SUCCESS;
        }

        DB::transaction(function () use (&$child, $parent, $linked) {
            if (! $child) {
                $child = new Child;
                $child->forceFill([
                    'lan' => Child::nextLan(),
                    'first_name' => 'QA',
                    'last_name' => 'Familytest',
                    'child_name' => self::CHILD,
                    'status' => 'Pending',
                    'classroom_override' => self::ROOM,
                    'enrollment_note' => 'Test child for parent-app testing. Not a real family.',
                ])->save();
            }

            if (! $linked) {
                AppParent::pin(ChildPerson::create([
                    'child_id' => $child->id,
                    'person_id' => $parent->id,
                    'relationship' => 'Test',
                    'is_guardian' => true,
                    'can_view_in_app' => true,
                    'source' => 'qa',
                ]));
            }
        });

        $this->info('Done: "'.self::CHILD.'" (#'.$child->id.') is linked to "'.self::PARENT.'".');

        return self::SUCCESS;
    }
}
