<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA round 6, B-33: the staff record's "AngelNest login" section printed the
 * account's role column — "Can sign in: Yes · teacher" for a Chores login.
 * It shows the login type now: Teacher, Kitchen, Chores or Director.
 */
class StaffRecordLoginTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_login_section_shows_the_login_type(): void
    {
        $director = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Ray Kader', 'must_change_password' => false]);

        $people = [
            'Chores' => User::factory()->create(['role' => 'teacher', 'login_type' => 'chores', 'name' => 'Chores Charlie', 'must_change_password' => false]),
            'Kitchen' => User::factory()->create(['role' => 'teacher', 'login_type' => 'kitchen', 'name' => 'Kitchen Kim', 'must_change_password' => false]),
            'Teacher' => User::factory()->create(['role' => 'teacher', 'name' => 'Teacher Tess', 'must_change_password' => false]),
            'Director' => $director,
        ];

        foreach ($people as $label => $person) {
            $html = $this->actingAs($director)->get(route('staff.show', [$person, 'tab' => 'details']))->assertOk()->getContent();

            $this->assertStringContainsString('<b data-login-type>Yes · '.$label, $html, $person->name);
            $this->assertStringNotContainsString('Yes · teacher', $html);
            $this->assertStringNotContainsString('Yes · admin', $html);
        }
    }
}
