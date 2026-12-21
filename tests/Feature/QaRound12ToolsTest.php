<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * QA, Dec 2026: the data tools (staff:merge for B-08, qa:cleanup for B-11)
 * and the OCFS note on Settings › Rooms & hours (B-09). Pretend data only.
 */
class QaRound12ToolsTest extends TestCase
{
    use RefreshDatabase;

    private function punch(User $u, string $day): int
    {
        return DB::table('time_punches')->insertGetId(['user_id' => $u->id, 'work_date' => $day, 'punched_at' => $day.' 08:00:00', 'type' => 'IN', 'source' => 'clock', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function shift(User $u, string $day): int
    {
        return DB::table('staff_shifts')->insertGetId(['week_start' => '2026-12-14', 'user_id' => $u->id, 'shift_date' => $day, 'day' => 1, 'starts_at' => 480, 'ends_at' => 960, 'classroom' => 'PreK', 'created_at' => now(), 'updated_at' => now()]);
    }

    /* ------------------------------------------------- B-08 staff:merge */

    public function test_staff_merge_plans_first_then_moves_history_but_never_a_day_twice(): void
    {
        $keep = User::factory()->create(['name' => 'Pat Sametest', 'role' => 'teacher', 'classroom' => 'PreK', 'employment' => 'FT']);
        $other = User::factory()->create(['name' => 'Pat  Sametest', 'role' => 'teacher', 'classroom' => 'Infant', 'employment' => 'FT', 'password' => 'Other-Password-1']);

        $this->punch($keep, '2026-12-14');
        $clash = $this->punch($other, '2026-12-14');
        $moves = $this->punch($other, '2026-12-15');
        $clashShift = $this->shift($other, '2026-12-14');
        $this->shift($keep, '2026-12-14');

        // Plan only: nothing changes, and the plan says what would.
        $this->artisan('staff:merge', ['keep' => $keep->staffId(), 'others' => [$other->staffId()]])
            ->expectsOutputToContain('PLAN ONLY')
            ->expectsOutputToContain('stays on '.$other->staffId())
            ->expectsOutputToContain('home room: '.$keep->staffId().' has "PreK"')
            ->assertSuccessful();
        $this->assertSame($other->id, (int) DB::table('time_punches')->where('id', $moves)->value('user_id'));
        $this->assertSame('FT', $other->fresh()->employment);

        $this->artisan('staff:merge', ['keep' => (string) $keep->id, 'others' => [(string) $other->id], '--apply' => true])->assertSuccessful();

        $this->assertSame($keep->id, (int) DB::table('time_punches')->where('id', $moves)->value('user_id'));
        // The day both worked stays apart: never two people's hours as one.
        $this->assertSame($other->id, (int) DB::table('time_punches')->where('id', $clash)->value('user_id'));
        $this->assertSame($other->id, (int) DB::table('staff_shifts')->where('id', $clashShift)->value('user_id'));
        // The duplicate is switched off, not deleted.
        $other->refresh();
        $this->assertSame('INACTIVE', $other->employment);
        $this->assertFalse(Hash::check('Other-Password-1', $other->password));
        $this->assertSame('PreK', $keep->fresh()->classroom);
        $this->assertDatabaseHas('activity_log', ['event' => 'staff_merged', 'subject_id' => $keep->id]);

        // And it can be put back.
        $batch = DB::table('data_cleanup_log')->where('table_name', 'time_punches')->value('batch');
        $this->artisan('staff:merge', ['--undo' => $batch])->assertSuccessful();
        $this->assertSame($other->id, (int) DB::table('time_punches')->where('id', $moves)->value('user_id'));
        $this->assertSame('FT', $other->fresh()->employment);
    }

    public function test_staff_merge_refuses_different_names_and_admin_accounts(): void
    {
        $keep = User::factory()->create(['name' => 'Pat Sametest', 'role' => 'teacher']);
        $someoneElse = User::factory()->create(['name' => 'Kim Othertest', 'role' => 'teacher']);
        $admin = User::factory()->create(['name' => 'Pat Sametest', 'role' => 'admin']);

        $this->artisan('staff:merge', ['keep' => (string) $keep->id, 'others' => [(string) $someoneElse->id], '--apply' => true])->assertFailed();
        $this->artisan('staff:merge', ['keep' => (string) $keep->id, 'others' => [(string) $admin->id], '--apply' => true])->assertFailed();
        $this->assertSame(0, DB::table('data_cleanup_log')->count());
    }

    /* ------------------------------------------------- B-11 qa:cleanup */

    public function test_qa_cleanup_lists_first_and_removes_only_with_force(): void
    {
        Storage::fake('public');
        Storage::fake();

        $tess = User::factory()->create(['name' => 'Teacher Tess (test)', 'email' => 'teacher.test@angelnest.test', 'role' => 'teacher', 'avatar_path' => 'avatars/tess.png', 'employment' => 'FT']);
        Storage::disk('public')->put('avatars/tess.png', 'photo');
        $real = User::factory()->create(['name' => 'Real Teacher', 'role' => 'teacher', 'employment' => 'FT']);
        $this->punch($tess, '2026-12-15');
        $realPunch = $this->punch($real, '2026-12-15');

        DB::table('staff_schedule_weeks')->insert(['week_start' => '2026-12-14', 'published_at' => null, 'created_at' => now(), 'updated_at' => now()]);
        $this->shift($real, '2026-12-15');

        Storage::put('child-imports/old-draft.png', 'qa-enrollment-form');
        touch(Storage::path('child-imports/old-draft.png'), now()->subDays(3)->getTimestamp());
        Storage::put('child-imports/today.png', 'in use right now');

        $this->artisan('qa:cleanup')
            ->expectsOutputToContain('== staff')
            ->expectsOutputToContain('== punches (1)')
            ->expectsOutputToContain('== drafts (2)')
            ->expectsOutputToContain('FILES TO DELETE (2)')
            ->expectsOutputToContain('DRY RUN')
            ->assertSuccessful();
        $this->assertSame('FT', $tess->fresh()->employment);
        $this->assertSame(1, DB::table('time_punches')->where('user_id', $tess->id)->count());
        Storage::assertExists('child-imports/old-draft.png');

        $this->artisan('qa:cleanup', ['--force' => true])->assertSuccessful();

        $this->assertSame('INACTIVE', $tess->fresh()->employment);
        $this->assertNull($tess->fresh()->avatar_path);
        $this->assertSame(0, DB::table('time_punches')->where('user_id', $tess->id)->count());
        $this->assertSame(0, DB::table('staff_schedule_weeks')->whereDate('week_start', '2026-12-14')->count());
        Storage::disk('public')->assertMissing('avatars/tess.png');
        Storage::assertMissing('child-imports/old-draft.png');
        Storage::assertExists('child-imports/today.png');
        // Real staff are not touched.
        $this->assertSame('FT', $real->fresh()->employment);
        $this->assertDatabaseHas('time_punches', ['id' => $realPunch]);
    }

    /* ------------------------------------------------- B-09 OCFS note */

    public function test_rooms_and_hours_says_the_warnings_wait_for_ocfs_and_keeps_them(): void
    {
        config(['daycare.ratios.Toddler' => 6, 'daycare.ny_ratio.Toddler' => 5]);
        $owner = User::factory()->create(['role' => 'admin', 'login_type' => 'director', 'job_role' => 'Director', 'must_change_password' => false]);

        $html = $this->actingAs($owner)->get(route('settings.rooms'))->assertOk()
            ->assertSee('Ratios marked ⚠ are waiting for OCFS confirmation.')
            ->getContent();

        $this->assertStringContainsString('data-ocfs-note', $html);
        $this->assertMatchesRegularExpression('/data-ratio-warning="[^"]+">⚠ Looser than New York/u', $html);
    }
}
