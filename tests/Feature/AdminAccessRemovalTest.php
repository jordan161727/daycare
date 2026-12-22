<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\StaffKiosk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * QA B-34: Teacher Tess was given a Director login on /staff/61 and there was
 * no way back — an admin's login type was plain text and Settings ›
 * Administrators was "the list, not the way in" — and the same save turned
 * her job from Assistant into Director.
 *
 * Now the login and the job are separate, and the director can set an admin
 * back to Teacher, Kitchen or Chores on the record or with "Remove admin
 * access", after a confirm, logged, never the last director or
 * administrator; the access goes at once.
 */
class AdminAccessRemovalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $tess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'admin', 'job_role' => 'Director', 'name' => 'Jordan Owner']);
        $this->tess = User::factory()->create(['role' => 'teacher', 'job_role' => 'Assistant', 'name' => 'Teacher Tess (test)']);
    }

    private function details(User $u, array $extra = []): array
    {
        return $extra + ['name' => $u->name, 'email' => $u->email, 'job_role' => $u->job_role];
    }

    private function makeDirector(): void
    {
        $this->actingAs($this->owner)->put(route('staff.update', $this->tess), $this->details($this->tess, ['login_type' => 'director']))
            ->assertSessionHasNoErrors();
        $this->tess->refresh();
    }

    public function test_the_reported_repro_keeps_the_job_and_can_be_set_back_on_the_record(): void
    {
        $this->makeDirector();
        $this->assertTrue($this->tess->isAdmin());
        $this->assertSame('Assistant', $this->tess->job_role, 'the login never changes the job');

        // The record now offers the choice, with the confirm.
        $html = $this->actingAs($this->owner)->get(route('staff.show', [$this->tess, 'tab' => 'details']))->assertOk()->getContent();
        // The Role select asks before an admin moves to a non-admin Role (23 Dec 2026).
        $this->assertStringContainsString('data-job-role data-was-admin="1"', $html);
        $this->assertStringContainsString('Remove Teacher Tess (test)’s admin access?', $html);

        // Not without the confirm…
        $this->actingAs($this->owner)->put(route('staff.update', $this->tess), $this->details($this->tess, ['login_type' => 'teacher']))
            ->assertSessionHasErrors(['login_type' => 'Confirm removing Teacher Tess (test)’s admin access to save this.']);
        $this->assertTrue($this->tess->fresh()->isAdmin());

        // …and with it.
        $this->actingAs($this->owner)->put(route('staff.update', $this->tess), $this->details($this->tess, ['login_type' => 'teacher', 'confirm_remove_admin' => '1']))
            ->assertSessionHasNoErrors();
        $fresh = $this->tess->fresh();
        $this->assertSame('teacher', $fresh->role);
        $this->assertSame('teacher', $fresh->loginType());
        $this->assertSame('Assistant', $fresh->job_role);
        $this->assertFalse((bool) $fresh->can_view_pay);

        $this->assertSame('admin_removed', DB::table('activity_log')->latest('id')->value('event'));
        $this->assertStringContainsString('Removed admin access from Teacher Tess (test) (Director → Teacher)', DB::table('activity_log')->latest('id')->value('text'));
    }

    public function test_the_job_never_changes_the_login_either(): void
    {
        $this->makeDirector();

        $this->actingAs($this->owner)->put(route('staff.update', $this->tess), $this->details($this->tess, ['job_role' => 'Lead Teacher', 'login_type' => 'director']))
            ->assertSessionHasNoErrors();
        $fresh = $this->tess->fresh();
        $this->assertSame('Lead Teacher', $fresh->job_role);
        $this->assertSame('director', $fresh->loginType());
    }

    public function test_remove_admin_access_on_settings_administrators_and_access_goes_at_once(): void
    {
        $this->makeDirector();
        $this->tess->setKioskPin('482915');
        $this->assertSame('ok', app(StaffKiosk::class)->identifyAdmin('482915')['status'], 'her PIN opens the tablet gear');
        $this->actingAs($this->tess)->get(route('settings.administrators'))->assertOk();

        $html = $this->actingAs($this->owner)->get(route('settings.administrators'))->assertOk()->getContent();
        $this->assertStringContainsString('data-remove-admin="'.$this->tess->id.'"', $html);
        $this->assertStringContainsString('Remove admin access', $html);

        $this->actingAs($this->owner)->post(route('settings.administrators.remove', $this->tess), ['confirmed' => '1'])
            ->assertRedirect(route('settings.administrators'))->assertSessionHas('success');

        $fresh = $this->tess->fresh();
        $this->assertFalse($fresh->isAdmin());
        $this->assertSame('Assistant', $fresh->job_role);
        // The director pages refuse her on her next request…
        $this->actingAs($fresh)->get(route('settings.administrators'))->assertStatus(403);
        // …and her PIN no longer opens the tablet gear.
        $this->assertSame('not_admin', app(StaffKiosk::class)->identifyAdmin('482915')['status']);
    }

    public function test_the_last_director_and_the_last_administrator_cannot_be_removed(): void
    {
        $html = $this->actingAs($this->owner)->get(route('settings.administrators'))->getContent();
        $this->assertStringContainsString('data-remove-admin-refused="'.$this->owner->id.'"', $html);

        $this->actingAs($this->owner)->post(route('settings.administrators.remove', $this->owner), ['confirmed' => '1'])
            ->assertSessionHas('error', 'Jordan Owner is the only administrator. Make someone else an administrator first.');

        // An office admin alongside: still the last director.
        User::factory()->create(['role' => 'admin', 'job_role' => 'Administrator']);
        $this->actingAs($this->owner)->post(route('settings.administrators.remove', $this->owner), ['confirmed' => '1'])
            ->assertSessionHas('error', 'Jordan Owner is the last director. Give someone else a Director login first.');
        $this->assertTrue($this->owner->fresh()->isOwner());
    }

    public function test_removing_your_own_access_warns_and_only_the_director_may_remove(): void
    {
        $this->makeDirector();

        // Tess (now a director too) on her own record: the warning names it as hers.
        $html = $this->actingAs($this->tess)->get(route('staff.show', [$this->tess, 'tab' => 'details']))->getContent();
        $this->assertStringContainsString('This removes YOUR OWN admin access', $html);
        $this->actingAs($this->tess)->put(route('staff.update', $this->tess), $this->details($this->tess, ['login_type' => 'kitchen']))
            ->assertSessionHasErrors(['login_type' => 'This removes your own admin access. Confirm removing Teacher Tess (test)’s admin access to save this.']);

        // An office admin may not take anyone's access.
        $office = User::factory()->create(['role' => 'admin', 'job_role' => 'Administrator']);
        $this->actingAs($office)->put(route('staff.update', $this->tess), $this->details($this->tess, ['login_type' => 'teacher', 'confirm_remove_admin' => '1']));
        $this->assertTrue($this->tess->fresh()->isAdmin());

        // Confirmed, her own: done, and she lands outside the director pages.
        $this->actingAs($this->tess)->post(route('settings.administrators.remove', $this->tess), ['confirmed' => '1'])->assertRedirect(route('dashboard'));
        $this->assertSame('teacher', $this->tess->fresh()->role);
    }
}
