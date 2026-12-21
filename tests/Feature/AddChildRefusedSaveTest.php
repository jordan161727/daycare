<?php

namespace Tests\Feature;

use App\Models\Child;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA, Dec 2026: a refused Add child came back with every field empty and no
 * message — usually. The server always sent the errors and the answers back;
 * live sync then reloaded the idle page as soon as another device saved, and
 * a reload asks for the page again without them. A page carrying errors, and
 * an Add form with unsaved answers, now tell live sync they are busy.
 *
 * Also: a future date of birth is refused unless the child is Pending, and
 * the page says what Active needs rather than "only the names".
 */
class AddChildRefusedSaveTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    public function test_names_only_as_active_is_refused_with_messages_and_the_answers_kept(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->from(route('children.create'))
            ->post(route('children.store'), ['first_name' => 'Rosa', 'last_name' => 'Lind', 'status' => 'Active'])
            ->assertRedirect(route('children.create'))
            ->assertSessionHasErrors(['status', 'activation', 'birth_date', 'mother_name', 'emergency_contact'])
            ->assertSessionHasInput(['first_name' => 'Rosa', 'last_name' => 'Lind', 'status' => 'Active']);

        $this->assertSame(0, Child::count());

        $page = $this->actingAs($admin)->get(route('children.create'));
        $page->assertOk()
            ->assertSee('Not ready to be Active')
            ->assertSee('value="Rosa"', false)
            ->assertSee('value="Lind"', false)
            // Live sync must not reload this page out from under the answers.
            ->assertSee('<span data-live-sync-busy hidden></span>', false);
    }

    public function test_every_kind_of_field_is_refilled_after_a_refusal(): void
    {
        $admin = $this->admin();

        // Pending, so the date is the only thing refused: more than a year out.
        $this->actingAs($admin)->from(route('children.create'))
            ->post(route('children.store'), [
                'first_name' => 'Rosa',
                'last_name' => 'Lind',
                'status' => 'Pending',
                'birth_date' => now()->addYears(3)->format('m/d/Y'),
                'schedule_days' => [1, 3, 5],
                'alerts' => [['type' => 'allergy', 'text' => 'Sesame']],
                'expected_hours_per_week' => '27.5',
            ])
            ->assertSessionHasErrors('birth_date');

        $html = $this->actingAs($admin)->get(route('children.create'))->getContent();

        $this->assertStringContainsString('That date of birth is more than a year from now.', $html);
        // The status radio and the wizard's own copy of it.
        $this->assertMatchesRegularExpression('/value="Pending"[^>]*checked/', $html);
        $this->assertStringContainsString('status: \'Pending\'', str_replace('"', '\'', $html));
        // The day buttons are drawn from the Alpine list.
        $this->assertMatchesRegularExpression("/days: JSON.parse\('\[1,3,5\]'\)/", $html);
        $this->assertStringContainsString('Sesame', $html);
        $this->assertStringContainsString('value="27.5"', $html);
        $this->assertStringContainsString('value="'.now()->addYears(3)->toDateString().'"', $html);
    }

    public function test_the_wizard_opens_on_the_step_with_the_first_error(): void
    {
        $admin = $this->admin();

        // Only the Enrol step is wrong: a hours figure that cannot be.
        $this->actingAs($admin)->from(route('children.create'))
            ->post(route('children.store'), ['first_name' => 'Rosa', 'last_name' => 'Lind', 'status' => 'Pending', 'expected_hours_per_week' => '500'])
            ->assertSessionHasErrors('expected_hours_per_week');

        $html = $this->actingAs($admin)->get(route('children.create'))->getContent();
        $this->assertMatchesRegularExpression('/index: [1-9]/', $html);
    }

    public function test_a_future_date_of_birth_is_refused_unless_pending(): void
    {
        $admin = $this->admin();
        $nextMonth = now()->addMonth()->format('m/d/Y');

        $this->actingAs($admin)->from(route('children.create'))
            ->post(route('children.store'), ['first_name' => 'Rosa', 'last_name' => 'Lind', 'status' => 'Active', 'birth_date' => $nextMonth])
            ->assertSessionHasErrors(['birth_date' => 'The date of birth can’t be in the future. Check the year, or save as Pending for a baby not born yet.']);

        $this->actingAs($admin)->from(route('children.create'))
            ->post(route('children.store'), ['first_name' => 'Rosa', 'last_name' => 'Lind', 'status' => 'Active', 'birth_date' => '01/01/2030'])
            ->assertSessionHasErrors('birth_date');

        // A baby due next month can hold a place on the waiting list.
        $this->actingAs($admin)->from(route('children.create'))
            ->post(route('children.store'), ['first_name' => 'Rosa', 'last_name' => 'Lind', 'status' => 'Pending', 'birth_date' => $nextMonth])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Child::count());
    }

    public function test_the_record_page_refuses_a_future_date_of_birth_too(): void
    {
        $child = Child::create(['lan' => '7001', 'first_name' => 'Rosa', 'last_name' => 'Lind', 'status' => 'Active', 'birth_date' => '2023-03-01']);

        $this->actingAs($this->admin())
            ->from(route('children.show', $child))
            ->put(route('children.card', [$child, 'child']), ['first_name' => 'Rosa', 'last_name' => 'Lind', 'birth_date' => now()->addMonth()->format('m/d/Y')])
            ->assertSessionHasErrors(['birth_date' => 'The date of birth can’t be in the future. Check the year.']);

        $this->assertSame('2023-03-01', $child->fresh()->birth_date->toDateString());
    }

    public function test_the_page_says_what_active_needs(): void
    {
        $this->actingAs($this->admin())->get(route('children.create'))
            ->assertOk()
            ->assertSee('First and last name are enough to save as Pending', false)
            ->assertSee('to save as Active, also add a date of birth, a parent or guardian and an emergency contact', false)
            ->assertDontSee('Only first and last name are required to save')
            // A blank form has nothing to lose.
            ->assertDontSee('<span data-live-sync-busy hidden></span>', false);
    }
}
