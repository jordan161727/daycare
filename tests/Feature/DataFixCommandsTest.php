<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Child;
use App\Models\ChildPerson;
use App\Models\DssDayMark;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * QA round 7: children:merge (B-07, the five Jace Millers) and
 * data:cleanup-qa (B-11). Both print a plan and write nothing unless given
 * --apply; both log every change so --undo puts it back.
 */
class DataFixCommandsTest extends TestCase
{
    use RefreshDatabase;

    private function jace(string $lan, string $born): Child
    {
        return Child::create(['lan' => $lan, 'first_name' => 'Jace', 'last_name' => 'Miller', 'status' => 'Active', 'birth_date' => $born, 'drop_off_time' => '07:00', 'pick_up_time' => '20:00']);
    }

    private function batch(): string
    {
        return (string) DB::table('data_cleanup_log')->latest('id')->value('batch');
    }

    public function test_merge_plans_first_then_moves_history_keeps_clashes_archives_and_undoes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $keep = $this->jace('10102', '2020-01-07');
        $other = $this->jace('10103', '2026-01-07');
        $mom = Person::create(['name' => 'Jessica Miller']);
        foreach ([$keep, $other] as $c) {
            ChildPerson::create(['child_id' => $c->id, 'person_id' => $mom->id, 'relationship' => 'Mother', 'is_guardian' => true]);
        }
        Attendance::create(['child_id' => $keep->id, 'attendance_date' => '2026-12-14', 'session' => 'FULL', 'signed_in_at' => '2026-12-14 08:00:00']);
        $clash = Attendance::create(['child_id' => $other->id, 'attendance_date' => '2026-12-14', 'session' => 'FULL', 'signed_in_at' => '2026-12-14 08:00:00']);
        $moves = Attendance::create(['child_id' => $other->id, 'attendance_date' => '2026-12-15', 'session' => 'FULL', 'signed_in_at' => '2026-12-14 08:00:00']);
        $mark = DssDayMark::create(['child_id' => $other->id, 'marked_on' => '2026-12-15', 'mark' => DssDayMark::ABSENT, 'created_by' => $admin->id]);

        // Plan only.
        $this->artisan('children:merge', ['keep' => '10102', 'others' => ['10103']])
            ->expectsOutputToContain('moves: 1 attendances, 1 dss_day_marks')
            ->expectsOutputToContain('stays on LAN 10103 (the kept record already has the same day or contact): 1 attendances, 1 child_people')
            ->expectsOutputToContain('LAN 10103 has date of birth 2026-01-07; LAN 10102 has 2020-01-07.')
            ->expectsOutputToContain('PLAN ONLY — nothing was changed.')
            ->assertSuccessful();
        $this->assertSame($other->id, $moves->fresh()->child_id);
        $this->assertSame('Active', $other->fresh()->status);

        // Written.
        $this->artisan('children:merge', ['keep' => '10102', 'others' => ['10103'], '--apply' => true])->assertSuccessful();
        $this->assertSame($keep->id, $moves->fresh()->child_id);
        $this->assertSame($keep->id, $mark->fresh()->child_id);
        $this->assertSame($other->id, $clash->fresh()->child_id, 'the same day stays put');
        $this->assertSame(1, ChildPerson::where('child_id', $keep->id)->count(), 'no contact twice');
        $this->assertSame(Child::ARCHIVED, $other->fresh()->status);
        $this->assertSame('Active', $other->fresh()->status_before_archive);
        $this->assertSame('2020-01-07', $keep->fresh()->birthDate()->toDateString(), 'the kept record is not changed');

        // Undone.
        $this->artisan('children:merge', ['--undo' => $this->batch()])->assertSuccessful();
        $this->assertSame($other->id, $moves->fresh()->child_id);
        $this->assertSame($other->id, $mark->fresh()->child_id);
        $this->assertSame('Active', $other->fresh()->status);
    }

    public function test_merge_refuses_different_names(): void
    {
        $this->jace('10102', '2020-01-07');
        Child::create(['lan' => '10200', 'first_name' => 'Jade', 'last_name' => 'Miller', 'status' => 'Active']);

        $this->artisan('children:merge', ['keep' => '10102', 'others' => ['10200'], '--apply' => true])
            ->expectsOutputToContain('Only records with the same name are merged.')->assertFailed();
    }

    public function test_qa_cleanup_plans_first_touches_only_test_data_and_undoes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $tess = User::factory()->create(['role' => 'teacher', 'name' => 'Teacher Tess (test)', 'email' => 'teacher.test@angelnest.test', 'password' => Hash::make('Known-pass-2026')]);
        $real = User::factory()->create(['role' => 'teacher', 'name' => 'Beth Jones']);
        $qaKid = Child::create(['lan' => '10117', 'first_name' => 'QA', 'last_name' => 'Testchild', 'status' => 'Inactive']);
        $family = Child::create(['lan' => '10059', 'first_name' => 'Aariz', 'last_name' => 'Alam', 'status' => 'Active']);
        $loose = Person::create(['name' => 'QA Pickup']);
        $linked = Person::create(['name' => 'QA Contact One']);
        ChildPerson::create(['child_id' => $family->id, 'person_id' => $linked->id, 'relationship' => 'Aunt']);
        $thread = DB::table('message_threads')->insertGetId(['kind' => 'room', 'child_id' => $family->id, 'created_at' => now(), 'updated_at' => now()]);
        $hi = DB::table('messages')->insertGetId(['thread_id' => $thread, 'direction' => 'out', 'channel' => 'app', 'body' => 'hi', 'user_id' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $junk = DB::table('messages')->insertGetId(['thread_id' => $thread, 'direction' => 'out', 'channel' => 'app', 'body' => 'zfdfdxcz', 'user_id' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $chore = DB::table('chores')->insertGetId(['name' => 'QA test chore', 'active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('staff_schedule_weeks')->insert(['week_start' => '2026-12-14', 'generated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('staff_shifts')->insert(['week_start' => '2026-12-14', 'user_id' => $real->id, 'shift_date' => '2026-12-14', 'day' => 1, 'starts_at' => '08:00', 'ends_at' => '16:00', 'classroom' => 'Toddler', 'role' => 'Lead', 'created_at' => now(), 'updated_at' => now()]);
        // Tess's punches and card; a test tap and a real day for Ava Cruz.
        $tess->forceFill(['card_hash' => 'x', 'card_issued_at' => now()])->save();
        $punchIn = DB::table('time_punches')->insertGetId(['user_id' => $tess->id, 'work_date' => '2026-12-14', 'punched_at' => '2026-12-14 16:43:16', 'type' => 'IN', 'source' => 'clock', 'recorded_by' => $tess->id, 'created_at' => now(), 'updated_at' => now()]);
        $realPunch = DB::table('time_punches')->insertGetId(['user_id' => $real->id, 'work_date' => '2026-12-14', 'punched_at' => '2026-12-14 08:00:00', 'type' => 'IN', 'source' => 'clock', 'recorded_by' => $real->id, 'created_at' => now(), 'updated_at' => now()]);
        $ava = Child::create(['lan' => '1003', 'first_name' => 'Ava', 'last_name' => 'Cruz', 'status' => 'Active']);
        $tap = DB::table('attendances')->insertGetId(['child_id' => $ava->id, 'attendance_date' => '2026-12-14', 'session' => 'FULL', 'signed_in_at' => '2026-12-14 13:14:39', 'signed_out_at' => '2026-12-14 13:15:17', 'created_at' => now(), 'updated_at' => now()]);
        $day = DB::table('attendances')->insertGetId(['child_id' => $ava->id, 'attendance_date' => '2026-12-11', 'session' => 'FULL', 'signed_in_at' => '2026-12-11 07:40:00', 'signed_out_at' => '2026-12-11 17:00:00', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('data:cleanup-qa')->expectsOutputToContain('PLAN ONLY')
            ->expectsOutputToContain('Unpublished staff schedule week of 2026-12-14 (1 shifts) — kept.')
            ->expectsOutputToContain('person '.$linked->id.' QA Contact One is still used (1 child_people) — left alone.')
            ->assertSuccessful();
        $this->assertNull($tess->fresh()->employment);

        $this->artisan('data:cleanup-qa', ['--apply' => true, '--drafts' => ['2026-12-14']])->assertSuccessful();
        $this->assertSame('INACTIVE', $tess->fresh()->employment);
        $this->assertFalse(Hash::check('Known-pass-2026', $tess->fresh()->password), 'cannot be signed into');
        $this->assertNull($real->fresh()->employment, 'real staff untouched');
        $this->assertSame(Child::ARCHIVED, $qaKid->fresh()->status);
        $this->assertNull(Person::find($loose->id));
        $this->assertNotNull(Person::find($linked->id));
        $this->assertNotNull(DB::table('messages')->where('id', $junk)->value('archived_at'));
        $this->assertNull(DB::table('messages')->where('id', $hi)->value('archived_at'), 'the family thread is left alone');
        $this->assertSame(0, (int) DB::table('chores')->where('id', $chore)->value('active'));
        $this->assertSame(0, DB::table('staff_shifts')->count());
        $this->assertSame(0, DB::table('staff_schedule_weeks')->count());
        $this->assertNull($tess->fresh()->card_issued_at, 'the issued card is taken back');
        $this->assertFalse(DB::table('time_punches')->where('id', $punchIn)->exists());
        $this->assertTrue(DB::table('time_punches')->where('id', $realPunch)->exists(), 'real staff punches untouched');
        $this->assertFalse(DB::table('attendances')->where('id', $tap)->exists(), 'the 38-second test tap goes');
        $this->assertTrue(DB::table('attendances')->where('id', $day)->exists(), 'a real day stays');

        $this->artisan('data:cleanup-qa', ['--undo' => $this->batch()])->assertSuccessful();
        $this->assertTrue(DB::table('time_punches')->where('id', $punchIn)->exists());
        $this->assertTrue(DB::table('attendances')->where('id', $tap)->exists());
        $this->assertNotNull($tess->fresh()->card_issued_at);
        $this->assertTrue(Hash::check('Known-pass-2026', $tess->fresh()->password));
        $this->assertNull($tess->fresh()->employment);
        $this->assertSame('Inactive', $qaKid->fresh()->status);
        $this->assertSame('QA Pickup', Person::find($loose->id)?->name);
        $this->assertNull(DB::table('messages')->where('id', $junk)->value('archived_at'));
        $this->assertSame(1, (int) DB::table('chores')->where('id', $chore)->value('active'));
        $this->assertSame(1, DB::table('staff_shifts')->count());
        $this->assertSame(1, DB::table('staff_schedule_weeks')->count());
    }

    public function test_qa_cleanup_refuses_a_draft_week_that_is_not_an_unpublished_draft(): void
    {
        $this->artisan('data:cleanup-qa', ['--drafts' => ['2026-12-21'], '--apply' => true])
            ->expectsOutputToContain('No unpublished staff schedule week starts on 2026-12-21.')->assertFailed();
    }
}
