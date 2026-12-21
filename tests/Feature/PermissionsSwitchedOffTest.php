<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOutbound;
use Tests\TestCase;

/**
 * Roles & permissions switched off (Jordan, 22 Dec 2026: the client doesn't
 * want it). Off is the default: no Settings tab, no staff Access tab, every
 * permissions page a 404, saved changes ignored, plain role access.
 * Test accounts only.
 */
class PermissionsSwitchedOffTest extends TestCase
{
    use FakesOutbound;
    use RefreshDatabase;

    public function test_permissions_are_off_by_default_and_nowhere_to_be_seen(): void
    {
        $this->fakeOutbound();
        config(['daycare.timesheet.clock.enabled' => false]);
        $this->assertFalse(Permissions::enabled());

        $owner = User::factory()->create(['name' => 'QA Owner', 'role' => 'admin', 'login_type' => 'director', 'job_role' => 'Director', 'must_change_password' => false]);
        $tess = User::factory()->create(['name' => 'Teacher Tess (test)', 'role' => 'teacher', 'login_type' => null, 'job_role' => 'Assistant', 'classroom' => 'Infant', 'classrooms' => ['Infant'], 'must_change_password' => false]);

        // No tab in Settings, no Access tab on the staff record.
        $this->actingAs($owner)->get(route('settings.rooms'))->assertOk()
            ->assertDontSee('Roles &amp; permissions', false)
            ->assertDontSee(route('settings.permissions'), false);
        $this->actingAs($owner)->get(route('staff.show', [$tess, 'tab' => 'details']))->assertOk()
            ->assertDontSee('data-access-tab', false);

        // Every page and save is a 404.
        $this->actingAs($owner)->get(route('settings.permissions'))->assertNotFound();
        $this->actingAs($owner)->get(route('settings.permissions.person', $tess))->assertNotFound();
        // ?tab=access opens Details, like any unknown tab (QA, 22 Dec 2026).
        $this->actingAs($owner)->get(route('staff.show', [$tess, 'tab' => 'access']))->assertOk()
            ->assertDontSee('data-access-table', false)->assertDontSee('data-access-tab', false);
        $this->actingAs($owner)->put(route('staff.permissions.update', $tess), ['permissions' => ['leave.approve' => 'allow']])->assertNotFound();
        $this->actingAs($owner)->put(route('settings.permissions.update'), ['role' => 'teacher', 'permissions' => []])->assertNotFound();
        $this->assertSame(0, DB::table('user_permissions')->count());

        // Changes saved while it was on are ignored: plain role access.
        DB::table('user_permissions')->insert([
            ['user_id' => $tess->id, 'permission' => 'leave.approve', 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $tess->id, 'permission' => 'messages.send', 'effect' => 'remove', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('role_permissions')->insert(['role' => 'teacher', 'permissions' => json_encode(['messages.send']), 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($tess)->get(route('leave.requests'))->assertForbidden();
        $this->actingAs($tess)->get(route('messages.index'))->assertOk();
        $this->actingAs($tess)->get(route('children.index'))->assertOk();
        $this->assertSame(Permissions::builtInDefaults('teacher'), Permissions::defaultsFor('teacher'));
    }
}
