<?php

namespace Database\Factories;

use App\Models\Child;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A made-up enrolled child for tests (QA automation, Dec 2026). Use as
 * ChildFactory::new()->inRoom('Toddler')->create(); the model does not need
 * HasFactory for that.
 *
 * @extends Factory<Child>
 */
class ChildFactory extends Factory
{
    protected $model = Child::class;

    public function definition(): array
    {
        return [
            'lan' => (string) $this->faker->unique()->numberBetween(900000, 999999),
            'first_name' => $this->faker->firstName(),
            'last_name' => 'Qa'.$this->faker->unique()->lastName(),
            'status' => 'Active',
            'classroom' => 'Toddler',
            'classroom_override' => 'Toddler',
            'dob' => now()->subYears(2)->subMonths(3)->toDateString(),
            'schedule_days' => [1, 2, 3, 4, 5], // ISO weekdays, Mon-Fri
            'drop_off_time' => '08:00',
            'pick_up_time' => '16:00',
        ];
    }

    public function inRoom(string $room): static
    {
        return $this->state(['classroom' => $room, 'classroom_override' => $room]);
    }

    public function named(string $first, string $last): static
    {
        return $this->state(['first_name' => $first, 'last_name' => $last]);
    }
}
