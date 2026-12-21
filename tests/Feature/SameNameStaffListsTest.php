<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA B-08: "Beth Jones" twice on the team — two people (different email,
 * phone, start date and room), so nothing is merged. Lists now tell them
 * apart by room, or staff ID where the room is the same; anyone with a name
 * of their own reads as before.
 */
class SameNameStaffListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_name_staff_are_told_apart_and_others_are_not_touched(): void
    {
        $owner = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Jordan Owner']);
        $infant = User::factory()->create(['role' => 'teacher', 'name' => 'Beth Jones', 'classroom' => 'Infant', 'employment' => 'FT']);
        $prek = User::factory()->create(['role' => 'teacher', 'name' => 'Beth  jones', 'classroom' => 'PreK', 'employment' => 'FT']);
        $solo = User::factory()->create(['role' => 'teacher', 'name' => 'Kelly Smith', 'classroom' => 'PreK']);

        $this->assertSame('Beth Jones · Infant', $infant->distinctName());
        $this->assertSame('Beth  jones · PreK', $prek->distinctName());
        $this->assertSame('Kelly Smith', $solo->distinctName());

        // Same room too: the staff ID tells them apart.
        $prek->forceFill(['classroom' => 'Infant'])->save();
        \Illuminate\Support\Once::flush();
        $this->assertSame('Beth Jones · '.$infant->staffId(), $infant->fresh()->distinctName());

        $html = $this->actingAs($owner)->get(route('staff.show', $infant))->assertOk()->getContent();
        $this->assertStringContainsString('data-same-name>'.$infant->staffId().'</span>', $html);
        $this->assertStringContainsString('data-same-name-note>Another Beth Jones is on the team — this is '.$infant->staffId().', Infant.', $html);

        $this->actingAs($owner)->get(route('teachers.index'))->assertOk()
            ->assertSee('Beth Jones · '.$infant->staffId())->assertSee('Kelly Smith');
    }
}
