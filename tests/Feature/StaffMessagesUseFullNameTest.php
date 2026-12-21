<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * QA round 5, B-20 again: staff save messages used the first word of the
 * name — "Chores’s details saved." for "Teacher Chores". Every staff
 * message now uses the name as the staff list shows it.
 */
class StaffMessagesUseFullNameTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->admin = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Office Admin', 'must_change_password' => false]);
        $this->staff = User::factory()->create(['role' => 'teacher', 'name' => 'Teacher Chores', 'classroom' => 'Toddler', 'employment' => 'FT', 'must_change_password' => false]);
    }

    public function test_details_saved_uses_the_full_name(): void
    {
        $this->actingAs($this->admin)
            ->put(route('staff.update', $this->staff), [
                'name' => 'Teacher Chores', 'email' => $this->staff->email, 'employment' => 'FT', 'classroom' => 'Toddler', 'job_role' => 'Assistant',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Teacher Chores’s details saved.');
    }

    public function test_password_set_uses_the_full_name(): void
    {
        $this->actingAs($this->admin)
            ->post(route('staff.password', $this->staff), ['password' => 'new-pass-123', 'password_confirmation' => 'new-pass-123'])
            ->assertSessionHas('success', 'Teacher Chores’s password has been set. Give it to them in person.');
    }

    public function test_card_ready_uses_the_full_name(): void
    {
        $this->actingAs($this->admin)
            ->post(route('staff.card.issue', $this->staff))
            ->assertSessionHas('success', fn ($message) => str_starts_with($message, 'Teacher Chores’s card is ready.'));
    }

    public function test_no_staff_message_is_built_from_the_first_name(): void
    {
        foreach (glob(app_path('Http/Controllers/*.php')) as $file) {
            $this->assertDoesNotMatchRegularExpression("/with\\('(success|status|error|warning)',\\s*\\\$\\w+->firstName\\(\\)/", file_get_contents($file), basename($file));
        }
    }
}
