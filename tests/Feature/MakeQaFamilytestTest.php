<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The QA Familytest command: plan first, one Pending test child, never touches other links. */
class MakeQaFamilytestTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_plans_then_creates_one_test_child_linked_only_to_the_test_parent(): void
    {
        $parent = Person::create(['name' => 'Test Parent (app testing)']);
        $other = new Child;
        $other->forceFill(['first_name' => 'Pretend', 'last_name' => 'Realchild', 'child_name' => 'Pretend Realchild', 'status' => 'Active', 'lan' => '99001'])->save();
        ChildPerson::create(['child_id' => $other->id, 'person_id' => $parent->id, 'relationship' => 'Test']);

        $this->artisan('qa:familytest')->expectsOutputToContain('PLAN ONLY')->expectsOutputToContain('Pretend Realchild (LAN 99001). Left as it is.')->assertSuccessful();
        $this->assertNull(Child::where('child_name', 'QA Familytest')->first());

        $this->artisan('qa:familytest --apply')->assertSuccessful();
        $this->artisan('qa:familytest --apply')->assertSuccessful();

        $children = Child::where('child_name', 'QA Familytest')->get();
        $this->assertCount(1, $children);
        $child = $children->first();
        $this->assertSame(['Pending', 'QA Test room'], [$child->status, $child->classroom]);

        $links = ChildPerson::where('child_id', $child->id)->get();
        $this->assertCount(1, $links);
        $this->assertSame($parent->id, $links->first()->person_id);
        $this->assertTrue((bool) $links->first()->is_app_parent);

        // The other child's link is untouched.
        $this->assertSame(1, ChildPerson::where('child_id', $other->id)->where('person_id', $parent->id)->count());
    }

    public function test_without_the_test_parent_it_creates_nothing(): void
    {
        $this->artisan('qa:familytest --apply')->assertFailed();
        $this->assertSame(0, Child::count());
    }
}
