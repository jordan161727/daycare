<?php

namespace Database\Factories;

use App\Models\Person;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A made-up grown-up (parent, pick-up, emergency contact) for tests. The
 * cell is in the 555-01xx fiction range, so it can never be a real phone.
 *
 * @extends Factory<Person>
 */
class PersonFactory extends Factory
{
    protected $model = Person::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->firstName().' Qa'.$this->faker->lastName(),
            'cell' => sprintf('(716) 555-01%02d', $this->faker->unique()->numberBetween(0, 99)),
            'email' => $this->faker->unique()->safeEmail(),
        ];
    }

    public function noCell(): static
    {
        return $this->state(['cell' => null]);
    }

    public function shortCell(): static
    {
        return $this->state(['cell' => '555-0199']);
    }
}
