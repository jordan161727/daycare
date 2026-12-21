<?php

namespace Database\Factories;

use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\Person;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Links a grown-up to a child: by default a guardian who gets texts and may
 * pick up, not yet the app grown-up.
 *
 * @extends Factory<ChildPerson>
 */
class ChildPersonFactory extends Factory
{
    protected $model = ChildPerson::class;

    public function definition(): array
    {
        return [
            'child_id' => fn () => ChildFactory::new()->create()->id,
            'person_id' => fn () => PersonFactory::new()->create()->id,
            'relationship' => 'Mother',
            'is_guardian' => true,
            'can_pickup' => true,
            'gets_texts' => true,
            'is_app_parent' => false,
        ];
    }

    public function between(Child $child, Person $person): static
    {
        return $this->state(['child_id' => $child->id, 'person_id' => $person->id]);
    }

    public function appParent(): static
    {
        return $this->state(['is_app_parent' => true]);
    }
}
