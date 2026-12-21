<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA 15 Dec 2026, item 1: "Create a new person" with Full name "QA Parent"
 * and a mobile already on file linked Maria Hibbert — another family's
 * mother — to QA Testchild, ticked for Pick-up and Emergency. Now a match
 * stops the save and says who it is; only an explicit link links, and a link
 * ticks nothing.
 */
class NewPersonNeverLinksSilentlyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Child $qa;

    private Person $maria;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);

        $promise = Child::create(['lan' => '10101', 'first_name' => 'Promise', 'last_name' => 'Hibbert', 'status' => 'Active', 'classroom' => 'Toddler']);
        $this->maria = Person::create(['name' => 'Maria Hibbert', 'cell' => Person::e164('(716) 555-0199')]);
        ChildPerson::create(['child_id' => $promise->id, 'person_id' => $this->maria->id, 'relationship' => 'Mother', 'is_guardian' => true, 'can_pickup' => true, 'is_emergency' => true]);

        $this->qa = Child::create(['lan' => '10117', 'first_name' => 'QA', 'last_name' => 'Testchild', 'status' => 'Active', 'classroom' => 'Toddler']);
    }

    private function create(array $extra = [])
    {
        return $this->actingAs($this->admin)->postJson(route('people.store'), $extra + [
            'child_id' => $this->qa->id, 'name' => 'QA Parent', 'cell' => '(716) 555-0199',
            'relationship' => 'Mother', 'can_pickup' => true, 'is_emergency' => true,
        ]);
    }

    public function test_a_new_person_with_a_number_on_file_links_nobody_and_shows_the_match(): void
    {
        $this->create()->assertStatus(409)
            ->assertJsonPath('status', 'match')
            ->assertJsonPath('reason', 'cell')
            ->assertJsonPath('message', 'Maria Hibbert already uses this number — link them instead?')
            ->assertJsonPath('match.id', $this->maria->id)
            ->assertJsonPath('match.children.0', 'Promise Hibbert')
            ->assertJsonPath('can_create_anyway', false);

        $this->assertSame(0, ChildPerson::where('child_id', $this->qa->id)->count(), 'nobody linked');
        $this->assertSame(0, Person::where('name', 'QA Parent')->count(), 'nobody created');
        $this->assertDontSeeClearedToCollect();

        // Even "create anyway" never gives a second person the same mobile.
        $this->create(['create_anyway' => true])->assertStatus(409);
        $this->assertSame(0, ChildPerson::where('child_id', $this->qa->id)->count());
    }

    public function test_linking_the_match_on_purpose_ticks_no_pick_up_and_no_emergency(): void
    {
        $this->create()->assertStatus(409);

        // "Link Maria Hibbert instead" — what both pages send.
        $this->actingAs($this->admin)->postJson(route('people.link', $this->maria), ['child_id' => $this->qa->id, 'relationship' => 'Mother'])->assertOk();

        $link = ChildPerson::where('child_id', $this->qa->id)->sole();
        $this->assertSame($this->maria->id, $link->person_id);
        $this->assertFalse((bool) $link->can_pickup);
        $this->assertFalse((bool) $link->is_emergency);
        $this->assertFalse((bool) $link->is_guardian);
        $this->assertDontSeeClearedToCollect();

        // Until ticked by hand.
        $this->actingAs($this->admin)->post(route('children.people.flags', [$this->qa, $this->maria]), ['can_pickup' => 1])->assertRedirect();
        $this->assertTrue((bool) $link->fresh()->can_pickup);
    }

    public function test_a_new_person_with_a_unique_number_is_created(): void
    {
        $this->create(['cell' => '(716) 555-0123'])->assertOk()->assertJsonPath('status', 'created');

        $person = Person::where('name', 'QA Parent')->sole();
        $this->assertNotSame($this->maria->id, $person->id);
        $link = ChildPerson::where('child_id', $this->qa->id)->sole();
        $this->assertSame($person->id, $link->person_id);
        $this->assertSame([], ChildPerson::where('person_id', $this->maria->id)->where('child_id', $this->qa->id)->pluck('id')->all());
    }

    public function test_the_same_name_with_another_number_asks_and_can_be_created_anyway(): void
    {
        $this->create(['name' => 'maria  hibbert', 'cell' => '(716) 555-0177'])->assertStatus(409)
            ->assertJsonPath('reason', 'name')
            ->assertJsonPath('can_create_anyway', true);
        $this->assertSame(0, ChildPerson::where('child_id', $this->qa->id)->count());

        $this->create(['name' => 'Maria Hibbert', 'cell' => '(716) 555-0177', 'create_anyway' => true])->assertOk()->assertJsonPath('status', 'created');
        $this->assertSame(2, Person::where('name', 'Maria Hibbert')->count());
    }

    public function test_both_pages_link_without_ticks_and_show_the_match(): void
    {
        $record = file_get_contents(resource_path('views/children/show.blade.php'));
        $this->assertStringContainsString("await this.send(`/people/\${id}/link`, { child_id: childId, relationship: this.relationship });", $record);
        $this->assertStringContainsString('data-person-match', $record);
        $this->assertStringContainsString('data-person-match', file_get_contents(resource_path('views/children/partials/people-step.blade.php')));
        $this->assertStringContainsString('can_pickup: false, is_guardian: false, is_emergency: false', file_get_contents(resource_path('views/children/partials/people-script.blade.php')));
    }

    private function assertDontSeeClearedToCollect(): void
    {
        $this->actingAs($this->admin)->get(route('children.show', $this->qa))->assertOk()->assertDontSee('Cleared to collect: Maria Hibbert');
    }
}
