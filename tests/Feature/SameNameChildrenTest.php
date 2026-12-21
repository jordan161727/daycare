<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use App\Services\RecordLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jordan, 16 Dec 2026: "I don't want same-name children duplicate." Two
 * children never share a first and last name (case and spaces ignored),
 * whatever their birthdays and whatever the status of the one on file —
 * on Add child, on the edit form, on the record's Child card, and from either
 * import. There is no "Continue anyway"; a real namesake takes a middle name
 * or initial.
 */
class SameNameChildrenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'must_change_password' => false]);
    }

    public function test_the_same_name_is_refused_whatever_the_birthday_or_status(): void
    {
        foreach (['Active', 'Pending', 'Inactive', 'Archived'] as $i => $status) {
            Child::query()->delete();
            Child::create(['lan' => (string) (9000 + $i), 'first_name' => 'Jace', 'last_name' => 'Miller', 'status' => $status, 'birth_date' => '2020-01-07']);

            $this->actingAs($this->admin)->post(route('children.store'), ['first_name' => ' jace', 'last_name' => 'MIL LER', 'status' => 'Pending', 'birth_date' => '03/03/2023', 'confirm_duplicate' => '1'])
                ->assertSessionHasErrors('duplicate');
            $this->assertSame(1, Child::count(), $status);
        }
    }

    public function test_renaming_on_the_record_card_to_a_name_on_file_is_refused(): void
    {
        Child::create(['lan' => '9100', 'first_name' => 'Jace', 'last_name' => 'Miller', 'status' => 'Active', 'birth_date' => '2020-01-07']);
        $jake = Child::create(['lan' => '9101', 'first_name' => 'Jake', 'last_name' => 'Miller', 'status' => 'Active', 'birth_date' => '2021-02-02']);

        $this->actingAs($this->admin)->from(route('children.show', $jake))
            ->put(route('children.card', [$jake, 'child']), ['first_name' => 'Jace', 'last_name' => 'Miller', 'birth_date' => '02/02/2021', RecordLock::FIELD => RecordLock::version($jake->fresh())])
            ->assertRedirect(route('children.show', $jake))
            ->assertSessionHasErrors('last_name');
        $this->assertSame('Jake', $jake->fresh()->first_name);
        $this->assertStringContainsString('Two children can’t share a name', session('errors')->first('last_name'));

        // Its own name, saved again, is not a duplicate of itself; another name is fine.
        $this->actingAs($this->admin)->put(route('children.card', [$jake, 'child']), ['first_name' => 'Jake', 'last_name' => 'Miller', 'birth_date' => '02/02/2021', RecordLock::FIELD => RecordLock::version($jake->fresh())])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('children.card', [$jake, 'child']), ['first_name' => 'Jace R.', 'last_name' => 'Miller', 'birth_date' => '02/02/2021', RecordLock::FIELD => RecordLock::version($jake->fresh())])
            ->assertSessionHasNoErrors();
        $this->assertSame('Jace R.', $jake->fresh()->first_name);
    }

    public function test_renaming_on_the_edit_form_is_refused_with_no_way_past(): void
    {
        Child::create(['lan' => '9200', 'first_name' => 'Jace', 'last_name' => 'Miller', 'status' => 'Pending']);
        $jake = Child::create(['lan' => '9201', 'first_name' => 'Jake', 'last_name' => 'Miller', 'status' => 'Pending']);

        $this->actingAs($this->admin)->put(route('children.update', $jake), ['first_name' => 'Jace', 'last_name' => 'Miller', 'status' => 'Pending', 'allow_duplicate' => '1'])
            ->assertSessionHasErrors('duplicate');
        $this->assertSame('Jake', $jake->fresh()->first_name);
    }
}
